<?php
/*
    Hunter-Style Email Finder API
    
    Features:
    - Catch-All Domain Detection
    - Double SMTP Verification
    - Confidence Scoring (0-100)
    - Detailed SMTP Transcript Logging
    
    Usage:
    curl "http://YOUR_SERVER/email-api.php?name=John%20Doe&domain=example.com"
    curl "http://YOUR_SERVER/email-api.php?name=John%20Doe&email=info@example.com"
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
set_time_limit(240);  // 4 minutes API timeout

$CFG = [
    'from_domain'    => 'verify.example.com',
    'max_retries'    => 2,
    'jitter_ms'      => [100, 300],
    'inter_probe_ms' => [50, 150],
    'logs_enabled'   => true,
    'logs_dir'       => __DIR__ . '/logs',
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

// ==================== SMTP VERIFICATION ====================

function smtp_verify_email($email, $timeout = 15, &$transcript = []) {
    $startAll = now_ms();
    $transcript[] = ['t' => $startAll, 'step' => 'begin', 'email' => $email];

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $transcript[] = ['t' => now_ms(), 'step' => 'validate', 'result' => 'invalid', 'reason' => 'invalid_format'];
        return ['status' => 'invalid', 'code' => null, 'message' => 'Invalid email format'];
    }

    [$local, $domain] = explode('@', $email, 2);
    $domain = idna($domain);

    global $CFG;
    $helo = $CFG['from_domain'];
    $mailFrom = 'verify@' . $helo;

    $mxs = mxlist($domain);
    $transcript[] = ['t' => now_ms(), 'step' => 'mx_lookup', 'domain' => $domain, 'mx_servers' => array_column($mxs, 'host')];

    if (empty($mxs) || (count($mxs) === 1 && $mxs[0]['prio'] === 999)) {
        $transcript[] = ['t' => now_ms(), 'step' => 'result', 'status' => 'invalid', 'reason' => 'no_mx_records'];
        return ['status' => 'invalid', 'code' => null, 'message' => 'No MX records found for domain'];
    }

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
        // Treat as "risky" (likely valid but couldn't confirm due to rate limit)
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
    return ['status' => 'unknown', 'code' => null, 'message' => 'Could not verify - all MX servers failed'];
}

// ==================== BATCH SMTP VERIFICATION (3 emails per connection) ====================

function smtp_verify_batch($emails, $domain, $timeout = 15) {
    global $CFG;
    
    $domain = idna($domain);
    $helo = $CFG['from_domain'];
    $mailFrom = 'verify@' . $helo;
    
    $results = [];
    foreach ($emails as $email) {
        $results[$email] = ['status' => 'unknown', 'code' => null, 'message' => 'Not checked'];
    }
    
    $mxs = mxlist($domain);
    if (empty($mxs) || (count($mxs) === 1 && $mxs[0]['prio'] === 999)) {
        foreach ($emails as $email) {
            $results[$email] = ['status' => 'invalid', 'code' => null, 'message' => 'No MX records'];
        }
        return $results;
    }
    
    foreach ($mxs as $mx) {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $fp = @stream_socket_client('tcp://' . $mx['host'] . ':25', $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        
        if (!$fp) continue;
        
        // Read banner
        $banner = readReply($fp, $timeout);
        if (!preg_match('/^220/', $banner)) {
            fclose($fp);
            continue;
        }
        
        // EHLO
        fwrite($fp, "EHLO {$helo}\r\n");
        $ehlo = readReply($fp, $timeout);
        
        // STARTTLS if available
        if (stripos($ehlo, 'STARTTLS') !== false) {
            fwrite($fp, "STARTTLS\r\n");
            $tls = readReply($fp, 8);
            if (preg_match('/^220/', $tls)) {
                @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                fwrite($fp, "EHLO {$helo}\r\n");
                readReply($fp, 8);
            }
        }
        
        // MAIL FROM
        fwrite($fp, "MAIL FROM:<{$mailFrom}>\r\n");
        $mailFromResp = readReply($fp, 10);
        
        if (!preg_match('/^250/', $mailFromResp)) {
            fwrite($fp, "QUIT\r\n");
            fclose($fp);
            continue;
        }
        
        // Check all emails in batch on same connection
        foreach ($emails as $email) {
            fwrite($fp, "RCPT TO:<{$email}>\r\n");
            $rcpt = readReply($fp, 10);
            
            preg_match('/^(\d{3})/', $rcpt, $codeMatch);
            $code = $codeMatch[1] ?? null;
            
            if (preg_match('/^25[01]/', $rcpt)) {
                $results[$email] = [
                    'status' => 'valid',
                    'code' => $code,
                    'message' => 'Mailbox exists',
                    'smtp_response' => $rcpt,
                    'mx_server' => $mx['host']
                ];
            } elseif (preg_match('/^55[0-4]/', $rcpt)) {
                $results[$email] = [
                    'status' => 'invalid',
                    'code' => $code,
                    'message' => 'Mailbox does not exist',
                    'smtp_response' => $rcpt,
                    'mx_server' => $mx['host']
                ];
            } elseif (preg_match('/^45[0-2]/', $rcpt)) {
                $results[$email] = [
                    'status' => 'risky',
                    'code' => $code,
                    'message' => 'Rate limited',
                    'smtp_response' => $rcpt,
                    'mx_server' => $mx['host']
                ];
            }
            
            // RSET to check next email on same connection
            fwrite($fp, "RSET\r\n");
            readReply($fp, 5);
            fwrite($fp, "MAIL FROM:<{$mailFrom}>\r\n");
            readReply($fp, 5);
        }
        
        fwrite($fp, "QUIT\r\n");
        @fclose($fp);
        break; // Successfully used this MX, no need to try others
    }
    
    return $results;
}

// ==================== CATCH-ALL DETECTION ====================

function detect_catch_all($domain, $timeout = 10) {
    $domain = idna($domain);
    
    // Generate random email that definitely doesn't exist
    $random = 'xyztest' . bin2hex(random_bytes(6)) . rand(1000, 9999) . '@' . $domain;
    
    $tx = [];
    $result = smtp_verify_email($random, $timeout, $tx);
    
    // If random email is accepted, domain is catch-all
    $isCatchAll = ($result['status'] === 'valid');
    
    return [
        'is_catch_all' => $isCatchAll,
        'test_email' => $random,
        'result' => $result['status'],
        'transcript' => $tx
    ];
}

// ==================== DOUBLE VERIFICATION ====================

function double_verify_email($email, $timeout = 12) {
    $tx1 = [];
    $result1 = smtp_verify_email($email, $timeout, $tx1);
    
    if ($result1['status'] !== 'valid') {
        return [
            'status' => $result1['status'],
            'double_verified' => false,
            'first_check' => $result1,
            'second_check' => null,
            'transcript' => $tx1
        ];
    }
    
    // Wait before second check
    sleep(2);
    
    $tx2 = [];
    $result2 = smtp_verify_email($email, $timeout, $tx2);
    
    $bothValid = ($result1['status'] === 'valid' && $result2['status'] === 'valid');
    
    return [
        'status' => $bothValid ? 'valid' : 'risky',
        'double_verified' => $bothValid,
        'first_check' => $result1,
        'second_check' => $result2,
        'transcript' => array_merge($tx1, $tx2)
    ];
}

// ==================== NAME PARSING & EMAIL GENERATION ====================

function split_clean_name($name) {
    $name = trim($name);
    if ($name === '') return [null, [], null];
    
    $name = preg_replace("/[^\p{L}\p{N}\s'\.\-]/u", ' ', $name);
    if (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        if ($t !== false) $name = $t;
    }
    $name = strtolower($name);
    
    $drop = ['mr', 'mrs', 'ms', 'miss', 'dr', 'prof', 'sir', 'madam', 'mx', 'shri', 'smt', 'kumari', 'ji', 'er', 'jr', 'sr', 'iii', 'iv'];
    $parts = preg_split('/[\s\.]+/', trim($name));
    $parts = array_values(array_filter($parts, fn($p) => $p !== '' && !in_array($p, $drop, true)));
    
    if (!$parts) return [null, [], null];

    $first = preg_replace('/[^a-z0-9]/', '', $parts[0]);
    $last = '';
    $middles = [];
    
    if (count($parts) >= 2) {
        $last = preg_replace('/[^a-z0-9]/', '', end($parts));
        if (count($parts) > 2) {
            for ($i = 1; $i < count($parts) - 1; $i++) {
                $middles[] = preg_replace('/[^a-z0-9]/', '', $parts[$i]);
            }
        }
    }
    return [$first ?: null, $middles, $last ?: null];
}

function generate_email_patterns($first, $middles, $last, $domain) {
    $patterns = [];
    
    // Get initials
    $fi = $first ? $first[0] : '';           // First initial
    $li = $last ? $last[0] : '';             // Last initial
    $f2 = $first && strlen($first) >= 2 ? substr($first, 0, 2) : $fi;  // First 2 chars
    $l2 = $last && strlen($last) >= 2 ? substr($last, 0, 2) : $li;     // Last 2 chars
    $f3 = $first && strlen($first) >= 3 ? substr($first, 0, 3) : $first;  // First 3 chars
    $l3 = $last && strlen($last) >= 3 ? substr($last, 0, 3) : $last;     // Last 3 chars
    
    // Middle name handling
    $mid = !empty($middles) ? $middles[0] : '';
    $mi = $mid ? $mid[0] : '';               // Middle initial
    $m2 = $mid && strlen($mid) >= 2 ? substr($mid, 0, 2) : $mi;
    
    // All separators used worldwide
    $seps = ['', '.', '_', '-'];
    
    // Priority-based add function (lower number = higher priority = tested first)
    // Priority 1 = Most common worldwide (first.last, flast)
    // Priority 2 = Common (f.last, first_last)
    // Priority 3 = Less common (last.first, initials)
    // Priority 4 = Rare patterns
    $addP = function($pattern, $email, $priority = 3) use (&$patterns, $domain) {
        $email = strtolower($email) . '@' . $domain;
        if (!isset($patterns[$email])) {
            $patterns[$email] = ['pattern' => $pattern, 'email' => $email, 'priority' => $priority];
        }
    };
    
    // Legacy $add function defaults to priority 3
    $add = function($pattern, $email) use ($addP) {
        $addP($pattern, $email, 3);
    };
    
    // ======== PRIORITY 1: MOST COMMON PATTERNS (first.last, flast, f.last) ========
    if ($first && $last) {
        // Priority 1 - Most common worldwide
        $addP("first.last", "{$first}.{$last}", 1);         // john.smith - MOST COMMON
        $addP("flast", "{$fi}{$last}", 1);                   // jsmith - VERY COMMON
        $addP("f.last", "{$fi}.{$last}", 1);                 // j.smith - VERY COMMON
        $addP("firstlast", "{$first}{$last}", 1);            // johnsmith - COMMON
        $addP("first_last", "{$first}_{$last}", 1);          // john_smith - COMMON
        
        // Priority 1 - CRITICAL: lfirst patterns (spasha, ckumar, rnaveen) - VERY COMMON IN INDIA
        $addP("lfirst", "{$li}{$first}", 1);                  // spasha, ckumar - VERY COMMON
        $addP("l.first", "{$li}.{$first}", 1);                // s.pasha
        
        // Priority 2 - Common patterns
        $addP("f_last", "{$fi}_{$last}", 2);                 // j_smith
        $addP("last.first", "{$last}.{$first}", 2);          // smith.john
        $addP("lastfirst", "{$last}{$first}", 2);            // smithjohn
        $addP("first", $first, 1);                            // john, prasad - VERY COMMON in India
        $addP("last", $last, 1);                              // smith, nityanand - VERY COMMON in India
        $addP("lastf", "{$last}{$fi}", 2);                   // smithj
        $addP("last.f", "{$last}.{$fi}", 2);                 // smith.j
        $addP("lf", "{$li}{$fi}", 1);                        // ts, gs (sree geddam → gs, thiruselvan subramaniyan → ts)
        
        // Priority 3 - Less common
        $addP("first-last", "{$first}-{$last}", 3);          // john-smith
        $addP("f-last", "{$fi}-{$last}", 3);                 // j-smith
        $addP("last_first", "{$last}_{$first}", 3);
        $addP("last-first", "{$last}-{$first}", 3);
        $addP("last_f", "{$last}_{$fi}", 3);
        $addP("last-f", "{$last}-{$fi}", 3);
        $addP("firstl", "{$first}{$li}", 3);                 // djangiti (devendra + j)
        $addP("first.l", "{$first}.{$li}", 3);               // sathyanarayan.s
        $addP("first_l", "{$first}_{$li}", 3);
        $addP("first-l", "{$first}-{$li}", 3);
        $addP("l_first", "{$li}_{$first}", 3);
        $addP("l-first", "{$li}-{$first}", 3);
        
        // Priority 4 - Rare patterns
        $addP("fl", "{$fi}{$li}", 1);                        // ts (thiruselvan subramaniyan)
        $addP("f.l", "{$fi}.{$li}", 4);
        $addP("f_l", "{$fi}_{$li}", 4);
        $addP("f-l", "{$fi}-{$li}", 4);
        $addP("l.f", "{$li}.{$fi}", 4);
        $addP("l_f", "{$li}_{$fi}", 4);
        $addP("l-f", "{$li}-{$fi}", 4);
        
        // Two/Three character combinations (Priority 4 - rare)
        $addP("f2last", "{$f2}{$last}", 4);
        $addP("f2.last", "{$f2}.{$last}", 4);
        $addP("f3last", "{$f3}{$last}", 4);
        $addP("f3.last", "{$f3}.{$last}", 4);
        $addP("lastf2", "{$last}{$f2}", 4);
        $addP("last.f2", "{$last}.{$f2}", 4);
        $addP("lastf3", "{$last}{$f3}", 4);
        $addP("last.f3", "{$last}.{$f3}", 4);
    }
    
    // ======== PRIORITY 1: F + MIDDLE NAME PATTERNS (VERY COMMON - like rkrishna) ========
    if ($first && !empty($middles)) {
        foreach ($middles as $idx => $midName) {
            if ($midName) {
                $midInit = $midName[0];
                
                // ===== STANDALONE MIDDLE NAME (VERY COMMON in Indian names) =====
                $addP("mid" . ($idx + 1), $midName, 1);  // just middle name alone (like nagateja, shwetha)
                
                // ===== INITIAL COMBINATIONS (f.m, m.f, m.l, etc.) =====
                $addP("f.m" . ($idx + 1), "{$fi}.{$midInit}", 2);      // f.m (first_init.mid_init)
                $addP("m" . ($idx + 1) . ".f", "{$midInit}.{$fi}", 2); // m.f (mid_init.first_init)
                $addP("fm" . ($idx + 1), "{$fi}{$midInit}", 2);        // fm (firstinit+midinit)
                $addP("m" . ($idx + 1) . "f", "{$midInit}{$fi}", 2);   // mf
                
                // fmid patterns - VERY COMMON (rkrishna, rvamshi)
                $addP("f.mid" . ($idx + 1), "{$fi}.{$midName}", 1);     // r.krishna
                $addP("fmid" . ($idx + 1), "{$fi}{$midName}", 1);       // rkrishna
                $addP("f_mid" . ($idx + 1), "{$fi}_{$midName}", 2);     // r_krishna
                
                // mfirst patterns - COMMON (zadhoni = z + adhoni)
                $addP("m" . ($idx + 1) . "first", "{$midInit}{$first}", 1);     // zadhoni
                $addP("m" . ($idx + 1) . ".first", "{$midInit}.{$first}", 2);   // z.adhoni
                
                // ===== MID + FIRST patterns (mid1first = midfirst) =====
                $addP("mid" . ($idx + 1) . "first", "{$midName}{$first}", 1);   // shwethanayana
                $addP("mid" . ($idx + 1) . ".first", "{$midName}.{$first}", 2);
                
                // mid + last patterns - VERY COMMON (vidyak = vidya + k)
                if ($last) {
                    $addP("mid" . ($idx + 1) . "last", "{$midName}{$last}", 1);    // vidyak - PRIORITY 1
                    $addP("mid" . ($idx + 1) . ".last", "{$midName}.{$last}", 1);  // vidya.k
                    $addP("mid" . ($idx + 1) . "_last", "{$midName}_{$last}", 3);
                    
                    // ===== MID_INIT + LAST_INIT (m.l) =====
                    $addP("m" . ($idx + 1) . ".l", "{$midInit}.{$li}", 2);  // m.l
                    $addP("m" . ($idx + 1) . "l", "{$midInit}{$li}", 2);    // ml
                    $addP("l.m" . ($idx + 1), "{$li}.{$midInit}", 2);       // l.m
                    $addP("lm" . ($idx + 1), "{$li}{$midInit}", 2);         // lm
                    
                    // lmid patterns (last initial + middle)
                    $addP("l.mid" . ($idx + 1), "{$li}.{$midName}", 2);
                    $addP("lmid" . ($idx + 1), "{$li}{$midName}", 2);
                    
                    // ===== LAST + MID patterns =====
                    $addP("lastmid" . ($idx + 1), "{$last}{$midName}", 1);   // parameshwarappavidya
                    $addP("last.mid" . ($idx + 1), "{$last}.{$midName}", 2);
                    
                    // ===== MID + LAST_INITIAL (mid1l) =====
                    $addP("mid" . ($idx + 1) . "l", "{$midName}{$li}", 1);   // vidyak (if last=k)
                    $addP("mid" . ($idx + 1) . ".l", "{$midName}.{$li}", 2);
                    
                    // ===== LAST + MID_INITIAL (lastm1) =====
                    $addP("lastm" . ($idx + 1), "{$last}{$midInit}", 1);   // parameshwarappat
                    $addP("last.m" . ($idx + 1), "{$last}.{$midInit}", 2);
                    
                    // ===== MID_INITIAL + LAST (m1last) =====
                    $addP("m" . ($idx + 1) . "last", "{$midInit}{$last}", 1);   // tparameshwarappa
                    $addP("m" . ($idx + 1) . ".last", "{$midInit}.{$last}", 2);
                    
                    // ===== 3-PART DOT PATTERNS (f.m.l, l.m.f, etc.) =====
                    $addP("f.m" . ($idx + 1) . ".l", "{$fi}.{$midInit}.{$li}", 2);   // f.m.l
                    $addP("l.m" . ($idx + 1) . ".f", "{$li}.{$midInit}.{$fi}", 2);   // l.m.f
                    $addP("f.mid" . ($idx + 1) . ".l", "{$fi}.{$midName}.{$li}", 2); // f.mid.l
                    $addP("l.mid" . ($idx + 1) . ".f", "{$li}.{$midName}.{$fi}", 2); // l.mid.f
                    
                    // ===== FULL NAME DOT PATTERNS =====
                    $addP("first.mid" . ($idx + 1) . ".last", "{$first}.{$midName}.{$last}", 1); // john.kumar.smith
                    $addP("last.mid" . ($idx + 1) . ".first", "{$last}.{$midName}.{$first}", 2);
                    $addP("mid" . ($idx + 1) . ".first.last", "{$midName}.{$first}.{$last}", 2);
                    $addP("mid" . ($idx + 1) . ".last.first", "{$midName}.{$last}.{$first}", 2);
                    
                    // ===== MIXED DOT PATTERNS =====
                    $addP("first.m" . ($idx + 1) . ".last", "{$first}.{$midInit}.{$last}", 1); // john.k.smith
                    $addP("first.mid" . ($idx + 1) . ".l", "{$first}.{$midName}.{$li}", 2);    // john.kumar.s
                    $addP("f.mid" . ($idx + 1) . ".last", "{$fi}.{$midName}.{$last}", 2);      // j.kumar.smith
                    $addP("last.m" . ($idx + 1) . ".first", "{$last}.{$midInit}.{$first}", 2);
                    $addP("last.mid" . ($idx + 1) . ".f", "{$last}.{$midName}.{$fi}", 2);
                    
                    // NEW: mid1 + last + first_initial (mousheenhm = mousheen + h + m)
                    $addP("mid" . ($idx + 1) . "lf", "{$midName}{$last}{$fi}", 1);  // mousheenhm - PRIORITY 1
                    $addP("mid" . ($idx + 1) . "l.f", "{$midName}{$last}.{$fi}", 2);
                    $addP("mid" . ($idx + 1) . ".l.f", "{$midName}.{$li}.{$fi}", 2); // mid.l.f
                    
                    // NEW: last + mid1_initial + first_initial (shrikantmb = shrikant + m + b)
                    $addP("lastm" . ($idx + 1) . "f", "{$last}{$midInit}{$fi}", 1);  // shrikantmb - PRIORITY 1
                    $addP("last.m" . ($idx + 1) . ".f", "{$last}.{$midInit}.{$fi}", 2);
                    
                    // ===== FIRST + LAST + MID_INITIAL (firstlastm1) =====
                    $addP("firstlastm" . ($idx + 1), "{$first}{$last}{$midInit}", 2);
                    $addP("first.last.m" . ($idx + 1), "{$first}.{$last}.{$midInit}", 2);
                    $addP("firstlast.m" . ($idx + 1), "{$first}{$last}.{$midInit}", 2);
                    
                    // ===== MID + FIRST + LAST_INITIAL (mid1firstl) =====
                    $addP("mid" . ($idx + 1) . "firstl", "{$midName}{$first}{$li}", 2);
                    $addP("mid" . ($idx + 1) . ".first.l", "{$midName}.{$first}.{$li}", 2);
                    
                    // ===== FIRST + MID + LAST combos =====
                    $addP("firstm" . ($idx + 1) . "last", "{$first}{$midInit}{$last}", 2);     // johnksmith
                    $addP("first.m" . ($idx + 1) . "last", "{$first}.{$midInit}{$last}", 2);   // john.ksmith
                    $addP("firstm" . ($idx + 1) . ".last", "{$first}{$midInit}.{$last}", 2);   // johnk.smith
                }
                
                // first + mid patterns
                $addP("first.mid" . ($idx + 1), "{$first}.{$midName}", 2);
                $addP("firstmid" . ($idx + 1), "{$first}{$midName}", 3);
                
                // NEW: first + mid_initial (nayanat = nayana + t)
                $addP("firstm" . ($idx + 1), "{$first}{$midInit}", 1);     // nayanat - PRIORITY 1
                $addP("first.m" . ($idx + 1), "{$first}.{$midInit}", 2);   // nayana.t
                
                // NEW: mid + first_initial (shwethan = shwetha + n, keerthanap = keerthana + p)
                $addP("mid" . ($idx + 1) . "f", "{$midName}{$fi}", 1);     // shwethan, keerthanap - PRIORITY 1
                $addP("mid" . ($idx + 1) . ".f", "{$midName}.{$fi}", 2);   // shwetha.n
            }
        }
    }
    
    // ======== WITH MIDDLE NAME/INITIAL ========
    if ($first && $last && $mi) {
        foreach ($seps as $s) {
            // first{sep}middle{sep}last
            $add("first{$s}m{$s}last", "{$first}{$s}{$mi}{$s}{$last}");
            $add("f{$s}m{$s}last", "{$fi}{$s}{$mi}{$s}{$last}");
            $add("f{$s}middle{$s}last", "{$fi}{$s}{$mid}{$s}{$last}");
            $add("first{$s}middle{$s}last", "{$first}{$s}{$mid}{$s}{$last}");
            
            // last{sep}first{sep}middle
            $add("last{$s}f{$s}m", "{$last}{$s}{$fi}{$s}{$mi}");
            $add("last{$s}first{$s}m", "{$last}{$s}{$first}{$s}{$mi}");
            
            // Combined initials
            $add("fm{$s}last", "{$fi}{$mi}{$s}{$last}");       // jm.smith
            $add("last{$s}fm", "{$last}{$s}{$fi}{$mi}");       // smith.jm
            $add("fmlast", "{$fi}{$mi}{$last}");               // jmsmith
            $add("lastfm", "{$last}{$fi}{$mi}");               // smithjm
            $add("firstm{$s}last", "{$first}{$mi}{$s}{$last}"); // jamesm.smith
        }
        
        // Full middle name
        if ($mid) {
            foreach ($seps as $s) {
                $add("first{$s}mid{$s}last", "{$first}{$s}{$mid}{$s}{$last}");
                $add("firstmidlast", "{$first}{$mid}{$last}");
            }
        }
    }
    
    // ======== MULTIPLE MIDDLE NAMES (3+ word names) ========
    if ($first && $last && count($middles) >= 1) {
        $allMids = implode('', $middles);                                    // kumarsingh
        $allMidsInit = implode('', array_map(fn($m) => $m[0], $middles));   // ks
        $allMidsDot = implode('.', array_map(fn($m) => $m[0], $middles));   // k.s
        $allMidsUnderscore = implode('_', $middles);                         // kumar_singh
        $allMidsDotFull = implode('.', $middles);                           // kumar.singh
        
        foreach ($seps as $s) {
            // First + all middle initials + last
            $add("f{$s}mids{$s}last", "{$fi}{$s}{$allMidsInit}{$s}{$last}");      // r.ks.yadav
            $add("first{$s}mids{$s}last", "{$first}{$s}{$allMidsInit}{$s}{$last}"); // ram.ks.yadav
            $add("fmidslast", "{$fi}{$allMidsInit}{$last}");                       // rksyadav
            
            // First + combined middle names + last
            $add("first{$s}allmids{$s}last", "{$first}{$s}{$allMids}{$s}{$last}"); // ram.kumarsingh.yadav
            $add("firstallmidslast", "{$first}{$allMids}{$last}");                  // ramkumarsinghyadav
            
            // All initials (for all words)
            $allInit = $fi . $allMidsInit . $li;                                    // rksy
            $add("allinit", $allInit);
            $add("allinit{$s}", implode($s, str_split($allInit)));                  // r.k.s.y
            
            // Last + all initials
            $add("last{$s}allinit", "{$last}{$s}{$fi}{$allMidsInit}");             // yadav.rks
            $add("lastallinit", "{$last}{$fi}{$allMidsInit}");                      // yadavrks
        }
        
        // With 2+ middle names - extra patterns
        if (count($middles) >= 2) {
            $secondMid = $middles[1] ?? '';
            $secondMidInit = $secondMid ? $secondMid[0] : '';
            $lastMid = end($middles);
            $lastMidInit = $lastMid ? $lastMid[0] : '';
            
            foreach ($seps as $s) {
                // First middle + last only (skip other middles)
                $add("f{$s}m1{$s}last", "{$fi}{$s}{$mi}{$s}{$last}");             // r.k.yadav
                
                // First + last middle + last
                $add("f{$s}lastmid{$s}last", "{$fi}{$s}{$lastMidInit}{$s}{$last}"); // r.s.yadav
                
                // Combined: first initial + all middle initials + last initial
                $add("fmidsl", "{$fi}{$allMidsInit}{$li}");                         // rksy
                
                // Last two parts combined (common in some regions)
                $lastTwo = $lastMid . $last;                                        // singhyadav
                $add("lasttwo", $lastTwo);
                $add("first{$s}lasttwo", "{$first}{$s}{$lastTwo}");                // ram.singhyadav
                $add("f{$s}lasttwo", "{$fi}{$s}{$lastTwo}");                        // r.singhyadav
                
                // Second name + last (skip first and other middles)
                $add("mid1{$s}last", "{$mid}{$s}{$last}");                          // kumar.yadav
                $add("mid1last", "{$mid}{$last}");                                   // kumaryadav
                
                // Full chain with dots
                $fullChain = $first . '.' . implode('.', $middles) . '.' . $last;
                $add("fullchain", $fullChain);                                       // ram.kumar.singh.yadav
            }
        }
    }
    
    // ======== 4-5 WORD NAME SPECIAL PATTERNS ========
    if ($first && $last && count($middles) >= 1) {
        // Get all parts as array
        $allParts = array_merge([$first], $middles, [$last]);
        $numParts = count($allParts);
        
        // All initials combined
        $allInitials = implode('', array_map(fn($p) => $p[0], $allParts));
        $add("initials_only", $allInitials);  // rksy for Ram Kumar Singh Yadav
        
        // First + Last only (skip all middles)
        foreach ($seps as $s) {
            $add("first{$s}last_skipmid", "{$first}{$s}{$last}");
        }
        
        // For 4+ word names: try different combinations
        if ($numParts >= 4) {
            $second = $allParts[1] ?? '';
            $third = $allParts[2] ?? '';
            $fourth = $allParts[3] ?? '';
            $si = $second ? $second[0] : '';
            $ti = $third ? $third[0] : '';
            $foi = $fourth ? $fourth[0] : '';
            
            foreach ($seps as $s) {
                // First two + last
                $add("first{$s}second{$s}last", "{$first}{$s}{$second}{$s}{$last}");
                $add("f{$s}s{$s}last", "{$fi}{$s}{$si}{$s}{$last}");
                
                // Combinations skipping middle parts
                if ($numParts >= 5) {
                    $fifth = $allParts[4] ?? '';
                    $fii = $fifth ? $fifth[0] : '';
                    
                    // First + third + last
                    $add("f{$s}t{$s}last", "{$fi}{$s}{$ti}{$s}{$last}");
                    
                    // All except one middle
                    $add("fstl", "{$fi}{$si}{$ti}{$li}");  // First 4 initials
                }
                
                // Second + third combined
                $add("second{$s}third", "{$second}{$s}{$third}");
                $add("secondthird", "{$second}{$third}");
                
                // Last two names
                $secondLast = $allParts[$numParts - 2] ?? '';
                $add("secondlast{$s}last", "{$secondLast}{$s}{$last}");
                $add("secondlastlast", "{$secondLast}{$last}");
            }
        }
    }
    
    // ======== SINGLE NAME PATTERNS (first, mid1, mid2, last) ========
    // Priority 1 for first/last (very common in Indian orgs), Priority 3 for middles
    if ($first) {
        $addP("first", $first, 1);                           // praveen, karuna
        $addP("first1", "{$first}1", 4);
        $addP("first01", "{$first}01", 4);
    }
    if ($last) {
        $addP("last", $last, 1);                             // rohan, saravanan, mahesh
        $addP("last1", "{$last}1", 4);
        $addP("last01", "{$last}01", 4);
    }
    
    // Middle names as standalone (common in some organizations)
    if (!empty($middles)) {
        foreach ($middles as $idx => $midName) {
            if ($midName) {
                $priority = ($idx === 0) ? 2 : 3;  // First middle = priority 2, others = 3
                $addP("mid" . ($idx + 1), $midName, $priority);  // kumar, singh
                $addP("mid" . ($idx + 1) . "1", "{$midName}1", 4);
            }
        }
    }
    
    // ======== NUMBERED PATTERNS (Common in large orgs) ========
    if ($first && $last) {
        foreach (['1', '01', '001', '2', '02'] as $num) {
            $add("first.last{$num}", "{$first}.{$last}{$num}");
            $add("flast{$num}", "{$fi}{$last}{$num}");
            $add("firstl{$num}", "{$first}{$li}{$num}");
        }
    }
    
    // ======== INDIAN NAMING PATTERNS (Common in India) ========
    if ($first && $last) {
        // In India, sometimes surname comes first
        foreach ($seps as $s) {
            // surname_givenname pattern
            $add("surname{$s}given", "{$last}{$s}{$first}");
        }
        
        // Combined without separator (Indian government emails)
        $add("lastfirst", "{$last}{$first}");
        $add("firstlast_nospace", "{$first}{$last}");
    }
    
    // ======== ACADEMIC/UNIVERSITY PATTERNS ========
    if ($first && $last) {
        // Many universities use these
        foreach ($seps as $s) {
            $add("f{$s}lastname", "{$fi}{$s}{$last}");  // Standard
        }
        // Username style (first 7-8 chars of last + first initial)
        if (strlen($last) >= 7) {
            $username = substr($last, 0, 7) . $fi;
            $add("username_style", $username);
        }
    }
    
    // ======== INITIALS ONLY ========
    if ($fi && $li) {
        $add("fl_init", "{$fi}{$li}");
        $add("lf_init", "{$li}{$fi}");
        if ($mi) {
            $add("fml_init", "{$fi}{$mi}{$li}");
            $add("flm_init", "{$fi}{$li}{$mi}");
        }
    }
    
    // ======== REVERSED PATTERNS (Used in some countries) ========
    if ($first && $last) {
        // Reversed first name
        $reversedFirst = strrev($first);
        $add("revfirst", $reversedFirst);
        
        // This catches edge cases where systems auto-generate
        $add("initial_full", "{$fi}{$last}");
        $add("full_initial", "{$first}{$li}");
    }
    
    // Sort by priority (lower = more common = tested first)
    $patternArray = array_values($patterns);
    usort($patternArray, fn($a, $b) => ($a['priority'] ?? 3) <=> ($b['priority'] ?? 3));
    
    return $patternArray;
}

// ==================== CONFIDENCE SCORING ====================

function calculate_confidence($smtpResult, $isCatchAll, $doubleVerified) {
    $score = 0;
    
    // SMTP check result (max 50 points)
    if ($smtpResult === 'valid') {
        $score += 50;
    } elseif ($smtpResult === 'unknown') {
        $score += 20;
    }
    
    // Not a catch-all domain (25 points)
    if (!$isCatchAll) {
        $score += 25;
    }
    
    // Double verification passed (25 points)
    if ($doubleVerified) {
        $score += 25;
    }
    
    return $score;
}

function get_verification_status($confidence) {
    if ($confidence >= 80) return 'valid';
    if ($confidence >= 50) return 'risky';
    if ($confidence >= 20) return 'unknown';
    return 'invalid';
}

// ==================== MAIN EMAIL FINDER ====================

function find_emails($name, $domain, $timeout = 12, $verbose = false) {
    $name = trim((string)$name);
    $domain = idna(trim((string)$domain));
    
    if ($name === '' || $domain === '') {
        return ['error' => 'Missing name or domain'];
    }
    
    $startTime = now_ms();
    
    // Step 1: Detect catch-all
    $catchAllResult = detect_catch_all($domain, $timeout);
    $isCatchAll = $catchAllResult['is_catch_all'];
    
    // Step 2: Parse name and generate patterns
    [$first, $middles, $last] = split_clean_name($name);
    if (!$first && !$last) {
        return ['error' => 'Could not parse name'];
    }
    
    $patterns = generate_email_patterns($first ?: '', $middles, $last ?: '', $domain);
    
    // Step 3: Verify patterns in BATCHES of 3 (faster!)
    $results = [];
    $foundValid = [];
    
    global $CFG;
    
    // Detailed log for debugging
    $detailedLog = [];
    $patternsTested = 0;
    
    // Process patterns in batches of 2
    $BATCH_SIZE = 2;
    $patternChunks = array_chunk($patterns, $BATCH_SIZE);
    
    foreach ($patternChunks as $chunk) {
        // Get emails from this batch
        $batchEmails = array_column($chunk, 'email');
        $patternsTested += count($batchEmails);
        
        // Batch verify all 2 emails on same SMTP connection
        $batchResults = smtp_verify_batch($batchEmails, $domain, $timeout);
        
        // Process batch results
        foreach ($chunk as $pattern) {
            $email = $pattern['email'];
            $smtpResult = $batchResults[$email] ?? ['status' => 'unknown', 'code' => null, 'message' => 'Not checked'];
            
            $logEntry = [
                'pattern' => $pattern['pattern'],
                'email' => $email,
                'priority' => $pattern['priority'] ?? 3,
                'batch_check' => true,
                'status' => $smtpResult['status'],
                'code' => $smtpResult['code'] ?? null
            ];
            
            $emailResult = [
                'email' => $email,
                'pattern' => $pattern['pattern'],
                'priority' => $pattern['priority'] ?? 3,
                'smtp_status' => $smtpResult['status'],
                'smtp_code' => $smtpResult['code'] ?? null,
                'smtp_message' => $smtpResult['message'] ?? null,
            ];
            
            // If valid email found in batch, do TRIPLE verification to confirm
            if ($smtpResult['status'] === 'valid' && !$isCatchAll) {
                
                // Triple verify this specific email
                sleep(1);
                $tx2 = [];
                $smtpResult2 = smtp_verify_email($email, $timeout, $tx2);
                
                if ($smtpResult2['status'] === 'valid' || $smtpResult2['status'] === 'risky') {
                    sleep(1);
                    $tx3 = [];
                    $smtpResult3 = smtp_verify_email($email, $timeout, $tx3);
                    
                    $emailResult['check_results'] = [
                        'check1' => $smtpResult['status'],
                        'check2' => $smtpResult2['status'],
                        'check3' => $smtpResult3['status']
                    ];
                    
                    // Count how many checks passed (valid or risky)
                    $passCount = 0;
                    if ($smtpResult['status'] === 'valid') $passCount++;
                    if ($smtpResult2['status'] === 'valid' || $smtpResult2['status'] === 'risky') $passCount++;
                    if ($smtpResult3['status'] === 'valid' || $smtpResult3['status'] === 'risky') $passCount++;
                    
                    if ($smtpResult3['status'] === 'valid') {
                        // All 3 checks passed - HIGH CONFIDENCE (100%)
                        $emailResult['triple_verified'] = true;
                        $emailResult['confidence'] = 100;
                        $emailResult['verification_status'] = 'verified';
                        $foundValid[] = $email;
                        $results[] = $emailResult;
                        $logEntry['result'] = 'VERIFIED (3/3 checks passed)';
                        $logEntry['action'] = 'STOP - Valid email found';
                        $detailedLog[] = $logEntry;
                        break 2; // STOP - Found verified email
                        
                    } elseif ($passCount >= 2) {
                        // 2/3 checks passed (likely 3rd was risky/rate-limited)
                        // STILL RETURN as likely valid - don't continue checking!
                        $emailResult['triple_verified'] = true;
                        $emailResult['confidence'] = 85;
                        $emailResult['verification_status'] = 'verified';
                        $emailResult['note'] = '2/3 checks passed - likely valid (3rd may be rate-limited)';
                        $foundValid[] = $email;
                        $results[] = $emailResult;
                        $logEntry['result'] = 'VERIFIED (2/3 checks passed)';
                        $logEntry['action'] = 'STOP - Likely valid email found';
                        $detailedLog[] = $logEntry;
                        break 2; // STOP - Found likely valid email
                    }
                } elseif ($smtpResult2['status'] === 'valid') {
                    // check2 valid but didn't get to check3 - still good
                    $emailResult['triple_verified'] = true;
                    $emailResult['confidence'] = 90;
                    $emailResult['verification_status'] = 'verified';
                    $emailResult['check_results'] = [
                        'check1' => $smtpResult['status'],
                        'check2' => $smtpResult2['status'],
                    ];
                    $foundValid[] = $email;
                    $results[] = $emailResult;
                    $logEntry['result'] = 'VERIFIED (2/2 checks passed)';
                    $detailedLog[] = $logEntry;
                    break 2;
                }
                
                // If we get here, reverification truly failed (both check2 and check3 invalid)
                $emailResult['triple_verified'] = false;
                $emailResult['confidence'] = 30;
                $emailResult['verification_status'] = 'failed_reverify';
            } elseif ($smtpResult['status'] === 'risky') {
                // 450 rate limit - email likely exists but we're blocked
                $emailResult['confidence'] = 70;
                $emailResult['verification_status'] = 'risky';
                $emailResult['triple_verified'] = false;
                $emailResult['note'] = 'Rate limited (450) - email likely exists';
                $foundValid[] = $email;
                $results[] = $emailResult;
                $logEntry['result'] = 'RISKY (rate limited - 450)';
                $detailedLog[] = $logEntry;
                break 2; // Stop - found likely valid email
            } elseif ($smtpResult['status'] === 'valid' && $isCatchAll) {
                $emailResult['confidence'] = 40;
                $emailResult['verification_status'] = 'risky';
                $emailResult['triple_verified'] = false;
            } else {
                $confidence = calculate_confidence($smtpResult['status'], $isCatchAll, false);
                $emailResult['confidence'] = $confidence;
                $emailResult['verification_status'] = get_verification_status($confidence);
                $emailResult['triple_verified'] = false;
            }
            
            $results[] = $emailResult;
            $detailedLog[] = $logEntry;
        }
        
        // Small delay between batches (safer for rate limiting)
        usleep(50000); // 50ms
    }
    
    // Sort by confidence (highest first)
    usort($results, fn($a, $b) => ($b['confidence'] ?? 0) <=> ($a['confidence'] ?? 0));
    
    $endTime = now_ms();
    
    // ===== SELECTIVE ERROR LOGGING (Only for failures) =====
    // Determine if we should log based on result type
    $logType = null;
    $hasRateLimit = false;
    
    // Check for rate limit (450 code) in any result
    foreach ($results as $res) {
        if (isset($res['smtp_code']) && preg_match('/^45[0-2]$/', $res['smtp_code'])) {
            $hasRateLimit = true;
            break;
        }
    }
    
    // Determine log type based on result
    if (empty($foundValid)) {
        // No valid emails found = FAILED
        $logType = 'failed';
    }
    
    if ($hasRateLimit) {
        $logType = 'ratelimit';
    }
    
    // Check if processing took too long (potential timeout)
    $processingTime = $endTime - $startTime;
    if ($processingTime > 180000) {  // > 3 minutes = timeout
        $logType = 'timeout';
    }
    
    // Log only if there's a failure type
    if ($CFG['logs_enabled'] && $logType !== null) {
        $logDir = $CFG['logs_dir'] . '/' . $logType;
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
        
        // Create unique log filename with timestamp
        $timestamp = date('Y-m-d_H-i-s');
        $safeName = preg_replace('/[^a-z0-9]/i', '_', substr($name, 0, 30));
        $logFile = $logDir . '/' . $timestamp . '_' . $safeName . '_' . $domain . '.json';
        
        $logData = [
            'log_type' => strtoupper($logType),
            'timestamp' => date('Y-m-d H:i:s'),
            'request' => [
                'name' => $name,
                'domain' => $domain,
                'timeout' => $timeout
            ],
            'name_parse' => [
                'first' => $first,
                'middles' => $middles,
                'last' => $last
            ],
            'catch_all_check' => [
                'is_catch_all' => $isCatchAll,
                'test_email' => $catchAllResult['test_email'] ?? null,
                'result' => $catchAllResult['result'] ?? null
            ],
            'patterns_tested' => $patternsTested,
            'patterns_total' => count($patterns),
            'verified_emails' => $foundValid,
            'processing_time_ms' => $processingTime,
            'has_rate_limit' => $hasRateLimit,
            'detailed_log' => $detailedLog,
            'all_results' => $results
        ];
        
        @file_put_contents($logFile, json_encode($logData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    
    return [
        'name' => $name,
        'domain' => $domain,
        'is_catch_all' => $isCatchAll,
        'catch_all_note' => $isCatchAll ? 'This domain accepts all emails. Verification may be unreliable.' : null,
        'patterns_tested' => $patternsTested,
        'verified_emails' => $foundValid,
        'verified_count' => count($foundValid),
        'results' => $results,
        'processing_time_ms' => $endTime - $startTime,
        'catch_all_check' => $verbose ? $catchAllResult : null,
        'detailed_log' => $verbose ? $detailedLog : null
    ];
}

function extract_domain_from_email($s) {
    $s = trim((string)$s);
    if (preg_match('/[A-Z0-9._%+\-]+@([A-Z0-9.\-]+\.[A-Z]{2,})/i', $s, $m)) {
        return strtolower($m[1]);
    }
    return '';
}

// ==================== EMAIL CACHE FUNCTIONS ====================

$CACHE_FILE = __DIR__ . '/email_cache.json';

function load_cache($cacheFile) {
    if (file_exists($cacheFile)) {
        $content = @file_get_contents($cacheFile);
        if ($content) {
            return json_decode($content, true) ?: [];
        }
    }
    return [];
}

function save_cache($cacheFile, $cache) {
    @file_put_contents($cacheFile, json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function get_cache_key($name, $domain) {
    return strtolower(trim($name)) . '|' . strtolower(trim($domain));
}

function get_from_cache($cacheFile, $name, $domain) {
    $cache = load_cache($cacheFile);
    $key = get_cache_key($name, $domain);
    return $cache[$key] ?? null;
}

function add_to_cache($cacheFile, $name, $domain, $email) {
    $cache = load_cache($cacheFile);
    $key = get_cache_key($name, $domain);
    $cache[$key] = $email;
    save_cache($cacheFile, $cache);
}

// ==================== API HANDLER ====================

$input = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== false) {
        $json = file_get_contents('php://input');
        $input = json_decode($json, true) ?: [];
    } else {
        $input = $_POST;
    }
} else {
    $input = $_GET;
}

$name = trim($input['name'] ?? '');
$domain = trim($input['domain'] ?? '');
$email = trim($input['email'] ?? '');
$timeout = isset($input['timeout']) ? max(5, min(30, (int)$input['timeout'])) : 12;
$verbose = isset($input['verbose']) && ($input['verbose'] === '1' || $input['verbose'] === 'true' || $input['verbose'] === true);
$skipCache = isset($input['skip_cache']) && ($input['skip_cache'] === '1' || $input['skip_cache'] === 'true' || $input['skip_cache'] === true);

// Extract domain from email if not provided
if ($domain === '' && $email !== '') {
    $domain = extract_domain_from_email($email);
}

// Validate required parameters
if ($name === '') {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'error' => 'Missing required parameter: name',
        'usage' => [
            'method' => 'GET or POST',
            'parameters' => [
                'name' => '(required) Full name of the person',
                'domain' => '(required if email not provided) Email domain',
                'email' => '(optional) Email to extract domain from',
                'timeout' => '(optional) SMTP timeout in seconds (default: 12)',
                'verbose' => '(optional) Include SMTP transcripts (1 or true)',
                'skip_cache' => '(optional) Skip cache lookup and force fresh search (1 or true)'
            ],
            'example' => 'curl "http://server/email-api.php?name=John%20Doe&domain=example.com"'
        ]
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($domain === '') {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'error' => 'Missing required parameter: domain or email'
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// ============ CHECK CACHE FIRST ============
if (!$skipCache) {
    $cachedEmail = get_from_cache($CACHE_FILE, $name, $domain);
    if ($cachedEmail) {
        // Return cached result immediately - CLEAN response
        echo json_encode([
            'status' => 'ok',
            'email' => $cachedEmail,
            'name' => $name,
            'domain' => $domain,
            'confidence' => 100,
            'verification_status' => 'verified',
            'source' => 'cache'
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

// Find emails (not in cache or skip_cache requested)
$result = find_emails($name, $domain, $timeout, $verbose);

if (isset($result['error'])) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'error' => $result['error']
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// ============ SAVE TO CACHE IF EMAIL FOUND ============
if (!empty($result['verified_emails'])) {
    $foundEmail = $result['verified_emails'][0]; // Save the first verified email
    add_to_cache($CACHE_FILE, $name, $domain, $foundEmail);
}

// Build CLEAN response (user only cares about the email)
if (!empty($result['verified_emails'])) {
    // SUCCESS - Email found
    $response = [
        'status' => 'ok',
        'email' => $result['verified_emails'][0],
        'name' => $result['name'],
        'domain' => $result['domain'],
        'confidence' => 100,
        'verification_status' => 'verified',
        'source' => 'fresh',
        'processing_time_ms' => $result['processing_time_ms']
    ];
    
    // Only show catch-all warning if relevant
    if ($result['is_catch_all']) {
        $response['is_catch_all'] = true;
        $response['catch_all_warning'] = $result['catch_all_note'];
    }
    
    // Verbose mode: include all details
    if ($verbose) {
        $response['patterns_tested'] = $result['patterns_tested'];
        $response['verified_emails'] = $result['verified_emails'];
        $response['results'] = $result['results'];
        if ($result['catch_all_check']) {
            $response['catch_all_check'] = $result['catch_all_check'];
        }
    }
} else {
    // FAILED - No email found
    $response = [
        'status' => 'not_found',
        'message' => 'Email not available',
        'name' => $result['name'],
        'domain' => $result['domain'],
        'patterns_tested' => $result['patterns_tested'],
        'processing_time_ms' => $result['processing_time_ms']
    ];
    
    // Verbose mode: show what was tried
    if ($verbose) {
        $response['is_catch_all'] = $result['is_catch_all'];
        $response['results'] = $result['results'];
    }
}

echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
