===============================================================================
                        EMAIL FINDER API
                      Complete Documentation
===============================================================================

An email finder API Script that uses SMTP verification to find 
anyone's email address. Just provide the name and domain!

===============================================================================
                           QUICK START
===============================================================================

API URL:
  http://YOUR_SERVER/email-api.php

Basic Example:
  curl "http://server/email-api.php?name=mahadevaswamy+harshitha&domain=mysururoyal.org"

Response (Simple Format):
  {
    "status": "ok",
    "email": "harshitha.m@mysururoyal.org",
    "name": "mahadevaswamy harshitha",
    "domain": "mysururoyal.org",
    "confidence": 100,
    "verification_status": "verified",
    "source": "fresh",
    "processing_time_ms": 15230
  }

Response (Not Found):
  {
    "status": "not_found",
    "message": "Email not available",
    "name": "john doe",
    "domain": "example.com",
    "patterns_tested": 63,
    "processing_time_ms": 45000
  }

===============================================================================
                          HOW IT WORKS
===============================================================================

STEP 1: Cache Check
  - First checks if email is already saved in cache file
  - If found, returns instantly (0 seconds!)
  
STEP 2: Catch-All Detection
  - Sends a random email to check if domain is catch-all
  - Catch-all domain = accepts any email address
  
STEP 3: Name Parsing
  - Splits name into first, middle, and last parts
  - Example: "mahadevaswamy harshitha" → first=mahadevaswamy, last=harshitha
  - Example: "nayana thippeswamy parameshwarappa" → first=nayana, mid=thippeswamy, last=parameshwarappa
  
STEP 4: Pattern Generation
  - Generates 60-180+ email patterns (depending on name length)
  - Sorts by priority (common patterns first)
  
STEP 5: BATCH SMTP Verification (NEW!)
  - Verifies patterns in BATCHES of 2 on same SMTP connection
  - 2-3x faster than checking one by one!
  
STEP 6: Triple Verification
  - When valid email is found, verifies 3 times
  - All 3 pass = 100% confidence
  - 2/3 pass = 85% confidence (3rd may be rate-limited)
  - Stops immediately after valid email found!
  
STEP 7: Cache & Return
  - Saves found email to cache
  - Returns simple response

===============================================================================
                          API PARAMETERS
===============================================================================

REQUIRED PARAMETERS:
--------------------
name        - Full name of the person
domain      - Email domain (e.g., gitam.edu, mysururoyal.org)

OPTIONAL PARAMETERS:
--------------------
email       - If domain not provided, extracts from this email
timeout     - SMTP timeout in seconds (default: 12)
verbose     - Set to 1 or true for detailed response with all results
skip_cache  - Set to 1 or true to skip cache and force fresh search

EXAMPLES:
---------
# Basic search (simple response)
curl "http://server/email-api.php?name=John+Doe&domain=example.com"

# Extract domain from email
curl "http://server/email-api.php?name=John+Doe&email=info@example.com"

# Force fresh search (skip cache)
curl "http://server/email-api.php?name=John+Doe&domain=example.com&skip_cache=1"

# Get detailed response with all patterns tested
curl "http://server/email-api.php?name=John+Doe&domain=example.com&verbose=1"

# POST request with JSON
curl -X POST -H "Content-Type: application/json" \
  -d '{"name":"John Doe","domain":"example.com"}' \
  http://server/email-api.php

===============================================================================
                          API RESPONSE
===============================================================================

SIMPLE RESPONSE (Default):
--------------------------
Success:
{
  "status": "ok",
  "email": "harshitha.m@mysururoyal.org",
  "name": "mahadevaswamy harshitha",
  "domain": "mysururoyal.org",
  "confidence": 100,
  "verification_status": "verified",
  "source": "fresh",
  "processing_time_ms": 15230
}

From Cache:
{
  "status": "ok",
  "email": "harshitha.m@mysururoyal.org",
  "name": "mahadevaswamy harshitha",
  "domain": "mysururoyal.org",
  "confidence": 100,
  "verification_status": "verified",
  "source": "cache"
}

Not Found:
{
  "status": "not_found",
  "message": "Email not available",
  "name": "john doe",
  "domain": "example.com",
  "patterns_tested": 63,
  "processing_time_ms": 45000
}

VERBOSE RESPONSE (verbose=1):
-----------------------------
{
  "status": "ok",
  "email": "harshitha.m@mysururoyal.org",
  "name": "mahadevaswamy harshitha",
  "domain": "mysururoyal.org",
  "confidence": 100,
  "verification_status": "verified",
  "source": "fresh",
  "processing_time_ms": 15230,
  "is_catch_all": false,
  "patterns_tested": 45,
  "verified_emails": ["harshitha.m@mysururoyal.org"],
  "results": [... detailed results for each pattern ...]
}

ERROR:
------
{
  "status": "error",
  "error": "Missing required parameter: name"
}

===============================================================================
                     CONFIDENCE LEVELS (NEW!)
===============================================================================

| Checks Passed | Confidence | Verification Status | Behavior          |
|---------------|------------|---------------------|-------------------|
| 3/3 valid     | 100%       | verified            | STOP immediately  |
| 2/3 valid     | 85-90%     | verified            | STOP immediately  |
| Risky (450)   | 70%        | risky               | STOP immediately  |
| Catch-all     | 40%        | risky               | Continue search   |
| Invalid       | 25%        | unknown             | Continue search   |

NEW: API now STOPS immediately when 2/3 checks pass!
Previously it would continue checking all patterns even after finding valid email.

===============================================================================
                     BATCH SMTP VERIFICATION (NEW!)
===============================================================================

BEFORE (Sequential):
  Pattern 1 → Check → Pattern 2 → Check → Pattern 3 → Check
  Each pattern = new SMTP connection = slower

NOW (Batch of 2):
  Pattern 1,2 → Same connection → Check both → 50ms delay
  Pattern 3,4 → Same connection → Check both → 50ms delay
  
PERFORMANCE IMPROVEMENT:
  - 2-3x faster verification
  - Fewer SMTP connections
  - Less likely to trigger rate limiting

===============================================================================
                           CACHING SYSTEM
===============================================================================

CACHE FILE: email_cache.json (same directory as API)

FORMAT:
{
  "name|domain": "email@domain.com"
}

EXAMPLE:
{
  "mahadevaswamy harshitha|mysururoyal.org": "harshitha.m@mysururoyal.org",
  "john doe|example.com": "john.doe@example.com"
}

BEHAVIOR:
- On API call, cache is checked first
- If in cache → Returns instantly
- If not in cache → SMTP verify → Save to cache → Return
- skip_cache=1 → Skips cache, forces fresh search

PERMISSIONS FIX (If cache not saving):
echo "{}" > /var/www/AI-Extractor/email_cache.json
chmod 666 /var/www/AI-Extractor/email_cache.json

===============================================================================
                           LOGGING SYSTEM
===============================================================================

LOGS ARE CREATED ONLY FOR FAILURES!
Success cases do not create logs (saves storage)

FOLDER STRUCTURE:
logs/
├── failed/      ← No email found
├── timeout/     ← Processing took > 3 minutes
├── error/       ← PHP error or exception
└── ratelimit/   ← 450 rate limit detected

WHEN LOGS ARE CREATED:
| Log Type   | Condition                    |
|------------|------------------------------|
| FAILED     | No valid email found         |
| TIMEOUT    | Processing time > 3 minutes  |
| ERROR      | PHP error/exception occurred |
| RATELIMIT  | SMTP 450 code received       |

NOTE: RATELIMIT logs are created even if email is found successfully.
This is for monitoring - helps you know when to rotate IP.

PERMISSIONS FIX (If logs not creating):
mkdir -p /var/www/AI-Extractor/logs/{failed,timeout,error,ratelimit}
chmod -R 777 /var/www/AI-Extractor/logs/

===============================================================================
                        EMAIL PATTERN LIST
===============================================================================

PATTERN COUNT BY NAME LENGTH:
| Name Words | Approx Patterns |
|------------|-----------------|
| 2 words    | ~60 patterns    |
| 3 words    | ~90 patterns    |
| 4 words    | ~120+ patterns  |
| 5 words    | ~180+ patterns  |

2-WORD NAME PATTERNS (First Last):
----------------------------------
first.last       → john.smith         (Priority 1 - Most Common)
flast            → jsmith             (Priority 1)
f.last           → j.smith            (Priority 1)
firstlast        → johnsmith          (Priority 1)
first_last       → john_smith         (Priority 1)
lfirst           → sjohn              (Priority 1 - Common in India)
l.first          → s.john             (Priority 1)
first            → john               (Priority 1)
last             → smith              (Priority 1)
fl               → js                 (Priority 1)
lf               → sj                 (Priority 1)
last.first       → smith.john         (Priority 2)
lastfirst        → smithjohn          (Priority 2)
lastf            → smithj             (Priority 2)
last.f           → smith.j            (Priority 2)
firstl           → johns              (Priority 3)
first.l          → john.s             (Priority 3)
... and many more

3-WORD NAME PATTERNS (First Mid Last):
--------------------------------------
Example: "nayana thippeswamy parameshwarappa"
→ first=nayana, mid=thippeswamy, last=parameshwarappa

mid              → thippeswamy        (Priority 1 - Standalone middle)
fmid1            → nthippeswamy       (Priority 1)
f.mid1           → n.thippeswamy      (Priority 1)
m1first          → tnayana            (Priority 1)
mid1first        → thippeswamynayana  (Priority 1)
mid1last         → thippeswamyparameshwarappa (Priority 1)
mid1l            → thippeswamyp       (Priority 1)
lastmid1         → parameshwarappathippeswamy (Priority 1)
mid1f            → thippeswamyn       (Priority 1)
first.mid1.last  → nayana.thippeswamy.parameshwarappa (Priority 1)
... 90+ patterns for 3-word names

===============================================================================
                        SMTP VERIFICATION
===============================================================================

SMTP RESPONSE CODES:
--------------------
| Code | Status  | Meaning                             |
|------|---------|-------------------------------------|
| 250  | VALID   | Email exists                        |
| 251  | VALID   | Forwarded, but exists               |
| 450  | RISKY   | Rate limited (IP blocked)           |
| 451  | RISKY   | Temporary failure                   |
| 550  | INVALID | Email does not exist                |
| 551  | INVALID | User not local                      |
| 553  | INVALID | Invalid mailbox                     |

VERIFICATION PROCESS:
1. DNS Lookup → Find MX servers
2. Connect to MX Server (port 25)
3. EHLO command → Server handshake
4. STARTTLS → Secure connection
5. MAIL FROM → Set sender
6. RCPT TO → Check email ← THIS IS THE KEY STEP!
7. Parse response
8. QUIT

TRIPLE VERIFICATION:
- When valid email found, verifies 3 times (1 second gap each)
- 3/3 pass → 100% confidence → STOP
- 2/3 pass → 85% confidence → STOP (NEW! Previously continued)
- 1/3 pass → Continue searching

===============================================================================
                         TIMEOUT SETTINGS
===============================================================================

| Setting           | Value        | Description                |
|-------------------|--------------|----------------------------|
| API Timeout       | 240s (4 min) | Maximum script execution   |
| SMTP Timeout      | 12s          | Per pattern timeout        |
| Log Threshold     | 180s (3 min) | Creates timeout log if exceeded |
| Batch Delay       | 50ms         | Delay between batches      |

===============================================================================
                          FILE STRUCTURE
===============================================================================

/var/www/AI-Extractor/
├── email-api.php          ← Main API file
├── email_cache.json       ← Cache storage
├── test-patterns.php      ← Bulk pattern tester (NEW!)
├── README.txt             ← This documentation
└── logs/
    ├── failed/            ← Failed search logs
    ├── timeout/           ← Timeout logs
    ├── error/             ← Error logs
    └── ratelimit/         ← Rate limit logs

===============================================================================
                          CONFIGURATION
===============================================================================

In email-api.php (Lines 31-38):

$CFG = [
    'from_domain'    => 'verify.example.com',  // Used in EHLO
    'max_retries'    => 2,                     // Retry attempts
    'jitter_ms'      => [100, 300],            // Random delay (anti-block)
    'inter_probe_ms' => [50, 150],             // Delay between checks
    'logs_enabled'   => true,                  // Enable/disable logging
    'logs_dir'       => __DIR__ . '/logs',     // Logs folder path
];

BATCH SIZE:
In find_emails function: $BATCH_SIZE = 2;  // Check 2 emails per connection

===============================================================================
                      RATE LIMIT (450 ERROR)
===============================================================================

PROBLEM:
Google and other providers block IPs that make too many SMTP connections.
Response contains 450 code.

DETECTION:
- API automatically detects 450 responses
- Creates log in logs/ratelimit/ (even if email found)
- Returns email with "risky" status (70% confidence)

NEW BEHAVIOR:
- If 450 is received during batch/triple check, API STOPS
- Returns found email instead of continuing all patterns
- Previously would timeout after checking 144 patterns!

SOLUTIONS:
1. Restart EC2 Server (gets new IP)
2. AWS Lambda IP Rotation (best solution)
3. Wait for some time (greylisting usually clears)

===============================================================================
                         DEPLOYMENT
===============================================================================

REQUIREMENTS:
- PHP 7.4 or higher
- Apache/Nginx web server
- Port 25 outbound open (for SMTP)
- intl extension (optional)

INSTALLATION:
1. Upload email-api.php to server
2. echo "{}" > email_cache.json
3. mkdir -p logs/{failed,timeout,error,ratelimit}
4. chmod 666 email_cache.json
5. chmod -R 777 logs/
6. chown -R www-data:www-data /var/www/AI-Extractor/

TEST:
curl "http://YOUR_SERVER/email-api.php?name=test&domain=gitam.edu"

===============================================================================
                          VERSION INFO
===============================================================================

Version: 3.0
Last Updated: December 2025

New in v3.0:
- BATCH SMTP Verification (2 emails per connection - 2x faster!)
- Simplified API Response (clean output by default)
- Verbose Mode (verbose=1 for detailed output)
- Smart Early Exit (stops when 2/3 checks pass)
- Improved Triple Verification (handles rate-limited responses)

Features:
- Best email finding
- 60-180+ email patterns (depending on name length)
- Indian name support (2-5 words)
- Caching system
- Selective error logging
- Triple SMTP verification
- Rate limit detection
- Batch processing

===============================================================================
