<?php
/*
    Email Check API - Simple Email Verification
    
    Verifies if an email exists with a single SMTP check.
    Much faster than email-finder as it makes only 1 request to verify.
    
    Usage:
    GET:  curl "http://YOUR_SERVER/email-check-api.php?email=john@example.com"
    POST: curl -X POST -d "email=john@example.com" "http://YOUR_SERVER/email-check-api.php"
    
    Response:
    {
        "status": "valid" | "invalid" | "risky" | "unknown",
        "email": "john@example.com",
        "verification": {
            "smtp_code": "250",
            "smtp_response": "2.1.5 OK",
            "mx_server": "mx.example.com",
            "is_catch_all": false
        },
        "confidence": 95,
        "verification_time_ms": 1234
    }
*/

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

error_reporting(0);
ini_set('display_errors', 0);
ignore_user_abort(true);
set_time_limit(60);  // 60 seconds timeout for single check

$CFG = [
    'from_domain'    => 'verify.example.com',
    'max_retries'    => 2,
    'jitter_ms'      => [100, 300],
    'timeout'        => 15,
    'logs_enabled'   => true,
    'logs_dir'       => __DIR__ . '/check-Log',
    'cache_enabled'  => true,
    'cache_file'     => __DIR__ . '/email_cache.json',
    'cache_expiry'   => 7 * 24 * 60 * 60,  // 7 days in seconds
];

// ==================== ERROR LOGGING FUNCTION ====================

function log_error($errorType, $errorMessage, $context = []) {
    global $CFG;
    if (!$CFG['logs_enabled']) return;
    
    $logDir = $CFG['logs_dir'] . '/error';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0777, true);
    }
    
    $timestamp = date('Y-m-d_H-i-s');
    $logFile = $logDir . '/' . $timestamp . '_' . $errorType . '.json';
    
    $logData = [
        'log_type' => 'ERROR',
        'error_type' => $errorType,
        'timestamp' => date('Y-m-d H:i:s'),
        'message' => $errorMessage,
        'context' => $context,
        'server' => $_SERVER['SERVER_NAME'] ?? 'localhost',
        'request_uri' => $_SERVER['REQUEST_URI'] ?? '',
        'request_params' => $_GET
    ];
    
    @file_put_contents($logFile, json_encode($logData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

// ==================== VERIFICATION LOGGING FUNCTION ====================

function log_verification($email, $result, $transcript = [], $isCatchAll = false, $confidence = 0, $timeMs = 0) {
    global $CFG;
    if (!$CFG['logs_enabled']) return;
    
    $logDir = $CFG['logs_dir'] . '/verification';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0777, true);
    }
    
    $timestamp = date('Y-m-d_H-i-s');
    $safeEmail = preg_replace('/[^a-z0-9@._-]/i', '_', $email);
    $logFile = $logDir . '/' . $timestamp . '_' . $safeEmail . '.json';
    
    $logData = [
        'log_type' => 'VERIFICATION',
        'timestamp' => date('Y-m-d H:i:s'),
        'email' => $email,
        'domain' => explode('@', $email)[1] ?? '',
        'result' => [
            'status' => $result['status'],
            'smtp_code' => $result['code'],
            'smtp_response' => $result['smtp_response'] ?? null,
            'mx_server' => $result['mx_server'],
            'message' => $result['message']
        ],
        'is_catch_all' => $isCatchAll,
        'confidence' => $confidence,
        'verification_time_ms' => $timeMs,
        'transcript' => $transcript,
        'server' => $_SERVER['SERVER_NAME'] ?? 'localhost',
        'request_uri' => $_SERVER['REQUEST_URI'] ?? '',
        'client_ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown'
    ];
    
    @file_put_contents($logFile, json_encode($logData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

// Global error handler to catch PHP errors
set_error_handler(function($severity, $message, $file, $line) {
    log_error('PHP_ERROR', $message, [
        'severity' => $severity,
        'file' => $file,
        'line' => $line
    ]);
    return false;
});

// Exception handler
set_exception_handler(function($exception) {
    log_error('EXCEPTION', $exception->getMessage(), [
        'file' => $exception->getFile(),
        'line' => $exception->getLine(),
        'trace' => $exception->getTraceAsString()
    ]);
    
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'error' => 'Internal server error'
    ], JSON_PRETTY_PRINT);
});

// ==================== UTILITY FUNCTIONS ====================

function jitter_sleep_ms($lo, $hi) {
    usleep(mt_rand((int)$lo, (int)$hi) * 1000);
}

function now_ms() {
    return (int)round(microtime(true) * 1000);
}

function idna($domain) {
    $domain = strtolower(trim($domain));
    if (function_exists('idn_to_ascii')) {
        $x = @idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($x) return $x;
    }
    return $domain;
}

function readReply($fp, $t = 15) {
    stream_set_timeout($fp, $t);
    $buf = '';
    while (($line = fgets($fp, 515)) !== false) {
        $buf .= $line;
        if (preg_match('/^\d{3}\s/', $line)) break;
    }
    return trim($buf);
}

function mxlist($domain) {
    $out = [];
    if (function_exists('getmxrr') && getmxrr($domain, $hosts, $weights)) {
        foreach ($hosts as $i => $h) {
            $out[] = ['host' => $h, 'prio' => $weights[$i] ?? 0];
        }
    } else {
        $mx = @dns_get_record($domain, DNS_MX);
        if (is_array($mx)) {
            foreach ($mx as $r) {
                if (!empty($r['target'])) {
                    $out[] = ['host' => $r['target'], 'prio' => $r['pri'] ?? 0];
                }
            }
        }
    }
    usort($out, fn($a, $b) => ($a['prio'] <=> $b['prio']) ?: strcmp($a['host'], $b['host']));
    if (!$out) $out[] = ['host' => $domain, 'prio' => 999];
    return $out;
}

// ==================== SMTP EMAIL VERIFICATION ====================

function verify_email($email, $timeout = 15, &$transcript = []) {
    $startAll = now_ms();
    $transcript[] = ['t' => $startAll, 'step' => 'begin', 'email' => $email];

    // Validate email format
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $transcript[] = ['t' => now_ms(), 'step' => 'validate', 'result' => 'invalid', 'reason' => 'invalid_format'];
        return [
            'status' => 'invalid',
            'code' => null,
            'message' => 'Invalid email format',
            'mx_server' => null
        ];
    }

    [$local, $domain] = explode('@', $email, 2);
    $domain = idna($domain);

    global $CFG;
    $helo = $CFG['from_domain'];
    $mailFrom = 'verify@' . $helo;

    // Get MX records
    $mxs = mxlist($domain);
    $transcript[] = ['t' => now_ms(), 'step' => 'mx_lookup', 'domain' => $domain, 'mx_servers' => array_column($mxs, 'host')];

    if (empty($mxs) || (count($mxs) === 1 && $mxs[0]['prio'] === 999)) {
        $transcript[] = ['t' => now_ms(), 'step' => 'result', 'status' => 'invalid', 'reason' => 'no_mx_records'];
        return [
            'status' => 'invalid',
            'code' => null,
            'message' => 'No MX records found for domain',
            'mx_server' => null
        ];
    }

    // Try each MX server
    foreach ($mxs as $mx) {
        $attempt = 0;
        retry_mx:
        $attempt++;
        $transcript[] = ['t' => now_ms(), 'step' => 'connect', 'mx' => $mx['host'], 'attempt' => $attempt];

        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $fp = @stream_socket_client('tcp://' . $mx['host'] . ':25', $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        
        if (!$fp) {
            $transcript[] = ['t' => now_ms(), 'step' => 'connect_fail', 'mx' => $mx['host'], 'error' => "$errno: $errstr"];
            if ($attempt <= $CFG['max_retries']) {
                jitter_sleep_ms(...$CFG['jitter_ms']);
                goto retry_mx;
            }
            continue;
        }

        // Read banner
        $banner = readReply($fp, $timeout);
        $transcript[] = ['t' => now_ms(), 'step' => 'banner', 'mx' => $mx['host'], 'response' => $banner];
        
        if (!preg_match('/^220/', $banner)) {
            fclose($fp);
            continue;
        }

        // EHLO
        fwrite($fp, "EHLO {$helo}\r\n");
        $ehlo = readReply($fp, $timeout);
        $transcript[] = ['t' => now_ms(), 'step' => 'ehlo', 'command' => "EHLO {$helo}", 'response' => $ehlo];

        // STARTTLS if available
        if (stripos($ehlo, 'STARTTLS') !== false) {
            fwrite($fp, "STARTTLS\r\n");
            $tls = readReply($fp, 8);
            $transcript[] = ['t' => now_ms(), 'step' => 'starttls', 'response' => $tls];
            
            if (preg_match('/^220/', $tls)) {
                @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                fwrite($fp, "EHLO {$helo}\r\n");
                $ehlo2 = readReply($fp, 8);
                $transcript[] = ['t' => now_ms(), 'step' => 'ehlo_tls', 'response' => $ehlo2];
            }
        }

        // MAIL FROM
        fwrite($fp, "MAIL FROM:<{$mailFrom}>\r\n");
        $mailFromResp = readReply($fp, 10);
        $transcript[] = ['t' => now_ms(), 'step' => 'mail_from', 'command' => "MAIL FROM:<{$mailFrom}>", 'response' => $mailFromResp];

        if (!preg_match('/^250/', $mailFromResp)) {
            fwrite($fp, "QUIT\r\n");
            fclose($fp);
            continue;
        }

        // RCPT TO - The key verification step
        fwrite($fp, "RCPT TO:<{$email}>\r\n");
        $rcpt = readReply($fp, 15);
        $transcript[] = ['t' => now_ms(), 'step' => 'rcpt_to', 'command' => "RCPT TO:<{$email}>", 'response' => $rcpt];

        // QUIT
        fwrite($fp, "QUIT\r\n");
        @fclose($fp);

        // Parse SMTP response code
        preg_match('/^(\d{3})/', $rcpt, $codeMatch);
        $code = $codeMatch[1] ?? null;

        // 250/251 = Success (mailbox exists)
        if (preg_match('/^25[01]/', $rcpt)) {
            $transcript[] = ['t' => now_ms(), 'step' => 'result', 'status' => 'valid', 'code' => $code, 'mx' => $mx['host']];
            return [
                'status' => 'valid',
                'code' => $code,
                'message' => 'Mailbox exists',
                'smtp_response' => $rcpt,
                'mx_server' => $mx['host']
            ];
        }

        // 550/551/552/553/554 = Permanent failure (mailbox doesn't exist)
        if (preg_match('/^55[0-4]/', $rcpt)) {
            $transcript[] = ['t' => now_ms(), 'step' => 'result', 'status' => 'invalid', 'code' => $code, 'mx' => $mx['host']];
            return [
                'status' => 'invalid',
                'code' => $code,
                'message' => 'Mailbox does not exist',
                'smtp_response' => $rcpt,
                'mx_server' => $mx['host']
            ];
        }

        // 450/451/452 = Temporary failure (greylisting/rate-limiting)
        if (preg_match('/^45[0-2]/', $rcpt)) {
            $transcript[] = ['t' => now_ms(), 'step' => 'greylist', 'code' => $code, 'mx' => $mx['host']];
            if ($attempt <= $CFG['max_retries']) {
                sleep(2); // Wait for greylisting
                goto retry_mx;
            }
            // Return as "risky" - email likely exists but we're rate limited
            return [
                'status' => 'risky',
                'code' => $code,
                'message' => 'Rate limited - email likely exists',
                'smtp_response' => $rcpt,
                'mx_server' => $mx['host']
            ];
        }

        // Other responses
        $transcript[] = ['t' => now_ms(), 'step' => 'unknown_response', 'code' => $code, 'response' => $rcpt];
    }

    $transcript[] = ['t' => now_ms(), 'step' => 'result', 'status' => 'unknown', 'reason' => 'all_mx_failed'];
    return ['status' => 'unknown', 'code' => null, 'message' => 'Could not verify - all MX servers failed', 'mx_server' => null];
}

// ==================== CATCH-ALL DETECTION ====================

function detect_catch_all($domain, $timeout = 10) {
    $domain = idna($domain);
    
    // Generate random email that definitely doesn't exist
    $random = 'xyztest' . bin2hex(random_bytes(6)) . rand(1000, 9999) . '@' . $domain;
    
    $tx = [];
    $result = verify_email($random, $timeout, $tx);
    
    // If random email is accepted, domain is catch-all
    return ($result['status'] === 'valid');
}

// ==================== CONFIDENCE SCORING ====================

function calculate_confidence($smtpResult, $isCatchAll) {
    $base = 0;
    
    switch ($smtpResult['status']) {
        case 'valid':
            $base = $isCatchAll ? 60 : 95;  // Catch-all domains get lower confidence
            break;
        case 'invalid':
            $base = 0;
            break;
        case 'risky':
            $base = 65;
            break;
        case 'unknown':
            $base = 30;
            break;
    }
    
    return min(100, max(0, $base));
}

// ==================== CACHE FUNCTIONS ====================

function load_cache() {
    global $CFG;
    if (!$CFG['cache_enabled']) return [];
    
    $cacheFile = $CFG['cache_file'];
    if (!file_exists($cacheFile)) return [];
    
    $content = @file_get_contents($cacheFile);
    if (!$content) return [];
    
    $cache = json_decode($content, true);
    return is_array($cache) ? $cache : [];
}

function save_cache($cache) {
    global $CFG;
    if (!$CFG['cache_enabled']) return;
    
    @file_put_contents($CFG['cache_file'], json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function get_from_cache($email) {
    global $CFG;
    if (!$CFG['cache_enabled']) return null;
    
    $cache = load_cache();
    $key = strtolower(trim($email));
    
    if (isset($cache[$key])) {
        $entry = $cache[$key];
        // Check if cache entry is expired
        if (isset($entry['timestamp']) && (time() - $entry['timestamp']) < $CFG['cache_expiry']) {
            return $entry;
        }
        // Entry expired, remove it
        unset($cache[$key]);
        save_cache($cache);
    }
    
    return null;
}

function add_to_cache($email, $result, $confidence, $isCatchAll) {
    global $CFG;
    if (!$CFG['cache_enabled']) return;
    
    $cache = load_cache();
    $key = strtolower(trim($email));
    
    $cache[$key] = [
        'email' => $email,
        'status' => $result['status'],
        'smtp_code' => $result['code'],
        'smtp_response' => $result['smtp_response'] ?? null,
        'mx_server' => $result['mx_server'],
        'message' => $result['message'],
        'is_catch_all' => $isCatchAll,
        'confidence' => $confidence,
        'timestamp' => time(),
        'cached_at' => date('Y-m-d H:i:s')
    ];
    
    save_cache($cache);
}

// ==================== API HANDLER ====================

$startTime = now_ms();

// Parse input
$input = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== false) {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
    } else {
        $input = $_POST;
    }
} else {
    $input = $_GET;
}

$email = trim($input['email'] ?? '');
$checkCatchAll = isset($input['check_catch_all']) ? filter_var($input['check_catch_all'], FILTER_VALIDATE_BOOLEAN) : true;
$verbose = isset($input['verbose']) ? filter_var($input['verbose'], FILTER_VALIDATE_BOOLEAN) : false;
$skipCache = isset($input['skip_cache']) ? filter_var($input['skip_cache'], FILTER_VALIDATE_BOOLEAN) : false;

// Validate required parameter
if ($email === '') {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'error' => 'Missing required parameter: email',
        'usage' => [
            'method' => 'GET or POST',
            'parameters' => [
                'email' => '(required) Email address to verify',
                'check_catch_all' => '(optional, default: true) Check if domain is catch-all',
                'verbose' => '(optional, default: false) Include SMTP transcript in response',
                'skip_cache' => '(optional, default: false) Skip cache and force fresh verification'
            ],
            'example' => 'GET /email-check-api.php?email=john@example.com'
        ]
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// Validate email format
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    log_error('INVALID_EMAIL', 'Invalid email format provided', ['email' => $email]);
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'error' => 'Invalid email format',
        'email' => $email
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// Extract domain
$emailParts = explode('@', $email);
$domain = $emailParts[1] ?? '';

// ============ CHECK CACHE FIRST ============
if (!$skipCache) {
    $cached = get_from_cache($email);
    if ($cached) {
        $endTime = now_ms();
        $response = [
            'status' => $cached['status'],
            'email' => $cached['email'],
            'domain' => $domain,
            'verification' => [
                'smtp_code' => $cached['smtp_code'],
                'smtp_response' => $cached['smtp_response'],
                'mx_server' => $cached['mx_server'],
                'message' => $cached['message'],
                'is_catch_all' => $cached['is_catch_all']
            ],
            'confidence' => $cached['confidence'],
            'verification_time_ms' => $endTime - $startTime,
            'source' => 'cache',
            'cached_at' => $cached['cached_at']
        ];
        echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

// Perform verification
$transcript = [];
$smtpResult = verify_email($email, $CFG['timeout'], $transcript);

// Check catch-all if enabled and email was valid
$isCatchAll = false;
if ($checkCatchAll && $smtpResult['status'] === 'valid') {
    $isCatchAll = detect_catch_all($domain);
}

// Calculate confidence
$confidence = calculate_confidence($smtpResult, $isCatchAll);

$endTime = now_ms();
$verificationTimeMs = $endTime - $startTime;

// Log the verification result
log_verification($email, $smtpResult, $transcript, $isCatchAll, $confidence, $verificationTimeMs);

// ============ SAVE TO CACHE ============
add_to_cache($email, $smtpResult, $confidence, $isCatchAll);

// Build response
$response = [
    'status' => $smtpResult['status'],
    'email' => $email,
    'domain' => $domain,
    'verification' => [
        'smtp_code' => $smtpResult['code'],
        'smtp_response' => $smtpResult['smtp_response'] ?? null,
        'mx_server' => $smtpResult['mx_server'],
        'message' => $smtpResult['message'],
        'is_catch_all' => $isCatchAll
    ],
    'confidence' => $confidence,
    'verification_time_ms' => $verificationTimeMs,
    'source' => 'fresh'
];

// Add transcript if verbose mode
if ($verbose) {
    $response['transcript'] = $transcript;
}

echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
