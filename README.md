<div align="center">

# 📧 Email Verification API

### Real-time SMTP Email Validation with Caching

[![PHP Version](https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![License](https://img.shields.io/badge/License-MIT-green?style=for-the-badge)](LICENSE)
[![PRs Welcome](https://img.shields.io/badge/PRs-welcome-brightgreen?style=for-the-badge)](CONTRIBUTING.md)
[![GitHub Stars](https://img.shields.io/github/stars/souravkr529/email-validator-php?style=for-the-badge&logo=github)](https://github.com/souravkr529/email-validator-php/stargazers)

**Verify if an email address exists with a single API call using real SMTP verification.**

[Features](#-features) •
[Installation](#-installation) •
[Usage](#-usage) •
[API Reference](#-api-reference) •
[Caching](#-caching) •
[How It Works](#-how-it-works)

---

</div>

## 🎯 What is Email Verification API?

Email Verification API is a **lightweight, self-hosted PHP solution** that validates email addresses in real-time by connecting directly to the recipient's mail server using SMTP protocol. Unlike regex-based validation, this API confirms whether the mailbox **actually exists**.

### Why Verify Emails?

| Problem | Impact |
|---------|--------|
| 📉 High bounce rates | Damages sender reputation |
| 💸 Wasted resources | Sending to non-existent addresses |
| 🚫 Blacklisting | ISPs block your domain |
| 📊 Bad data quality | Skewed analytics & metrics |

**This API solves all these problems with real-time SMTP verification!**

---

## ✨ Features

<table>
<tr>
<td>

### 🔍 Core Features
- ✅ **Real SMTP Verification** - Connects to actual mail servers
- ✅ **Single API Call** - One request, instant result
- ✅ **Catch-All Detection** - Identifies domains that accept all emails
- ✅ **Confidence Scoring** - 0-100% confidence level
- ✅ **Smart Caching** - 7-day cache for instant repeat lookups

</td>
<td>

### ⚡ Performance
- 🚀 **Fast Response** - 2-5 seconds (fresh), 1ms (cached)
- 🔄 **Auto Retry** - Handles temporary failures
- 🔒 **TLS Support** - Secure SMTP connections
- 🌐 **MX Fallback** - Tries multiple mail servers
- 📝 **REST API** - GET & POST support

</td>
</tr>
</table>

---

## 📦 Installation

### Prerequisites

- PHP 7.4 or higher
- PHP Sockets extension enabled
- Port 25 outbound access (for SMTP)

### Quick Start

```bash
# Clone the repository
git clone https://github.com/souravkr529/email-validator-php.git

# Navigate to directory
cd email-validator-php

# Start PHP development server
php -S localhost:8080

# Test the API
curl "http://localhost:8080/email-check-api.php?email=test@example.com"
```

---

## 🚀 Usage

### Basic Request

```bash
# GET Request
curl "https://your-server.com/email-check-api.php?email=john@example.com"

# POST Request (JSON)
curl -X POST \
  -H "Content-Type: application/json" \
  -d '{"email": "john@example.com"}' \
  "https://your-server.com/email-check-api.php"
```

### Response Examples

**Fresh Verification (First Time):**
```json
{
    "status": "valid",
    "email": "john@example.com",
    "domain": "example.com",
    "verification": {
        "smtp_code": "250",
        "smtp_response": "250 2.1.5 Recipient OK",
        "mx_server": "mail.example.com",
        "message": "Mailbox exists",
        "is_catch_all": false
    },
    "confidence": 95,
    "verification_time_ms": 2345,
    "source": "fresh"
}
```

**Cached Response (Instant - 1ms):**
```json
{
    "status": "valid",
    "email": "john@example.com",
    "domain": "example.com",
    "confidence": 95,
    "verification_time_ms": 1,
    "source": "cache"
}
```

---

## 📖 API Reference

### Endpoint

```
GET/POST /email-check-api.php
```

### Request Parameters

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `email` | string | ✅ Yes | - | Email address to verify |
| `check_catch_all` | boolean | No | `true` | Check if domain is catch-all |
| `verbose` | boolean | No | `false` | Include SMTP transcript in response |
| `skip_cache` | boolean | No | `false` | Force fresh verification (bypass cache) |

### Response Status Codes

| Status | SMTP Code | Meaning | Confidence |
|--------|-----------|---------|------------|
| `valid` | 250/251 | ✅ Email exists | 95% |
| `invalid` | 550-554 | ❌ Email doesn't exist | 0% |
| `risky` | 450-452 | ⚠️ Rate limited, likely exists | 65% |
| `unknown` | - | ❓ Couldn't verify | 30% |

### Response Fields

| Field | Description |
|-------|-------------|
| `status` | Verification status (valid/invalid/risky/unknown) |
| `email` | Email address that was verified |
| `domain` | Domain part of the email |
| `verification` | SMTP details (only in fresh responses) |
| `confidence` | Confidence score 0-100 |
| `verification_time_ms` | Time taken in milliseconds |
| `source` | `fresh` or `cache` |

---

## 💾 Caching

The API automatically caches all verification results for **7 days** to provide instant responses on repeat lookups.

### How Caching Works

```mermaid
flowchart TD
    A[API Request] --> B{Check Cache}
    B -->|Cache Hit| C[Return Cached Result<br/>⚡ 1ms]
    B -->|Cache Miss| D[SMTP Verification<br/>⏱️ 2-5 seconds]
    D --> E[Save to Cache]
    E --> F[Return Fresh Result]
    C --> G[Response to Client]
    F --> G
```

### Cache Configuration

```php
'cache_enabled'  => true,
'cache_file'     => __DIR__ . '/email_valid_cache.json',
'cache_expiry'   => 7 * 24 * 60 * 60,  // 7 days
```

### Cache File Format (Compact)

```json
{
    "john@example.com": {
        "status": "valid",
        "confidence": 95,
        "timestamp": 1766471935
    }
}
```

> **Note:** Cache stores only essential data (~50 bytes per email) to save disk space.

### Skip Cache

Force fresh verification by adding `skip_cache=true`:

```bash
curl "http://localhost:8080/email-check-api.php?email=john@example.com&skip_cache=true"
```

---

## 🔧 How It Works

### Complete Verification Flow

```mermaid
sequenceDiagram
    participant Client
    participant API
    participant Cache
    participant DNS
    participant MX as Mail Server

    Client->>API: GET /email-check-api.php?email=john@example.com
    
    API->>Cache: Check email_valid_cache.json
    
    alt Cache Hit
        Cache-->>API: Return cached status
        API-->>Client: Instant response (1ms)
    else Cache Miss
        API->>DNS: Query MX records
        DNS-->>API: Return MX servers
        
        API->>MX: SMTP Connection (Port 25)
        MX-->>API: 220 Ready
        
        API->>MX: EHLO + STARTTLS
        MX-->>API: 250 OK
        
        API->>MX: MAIL FROM + RCPT TO
        MX-->>API: 250 Recipient OK ✅
        
        API->>MX: QUIT
        
        API->>Cache: Save result
        API-->>Client: Fresh response (2-5s)
    end
```

### SMTP Verification Steps

```
┌─────────────────────────────────────────────────────────────┐
│                    EMAIL VERIFICATION FLOW                   │
├─────────────────────────────────────────────────────────────┤
│                                                              │
│  ┌──────────┐    ┌───────────┐    ┌──────────────────────┐  │
│  │  INPUT   │───▶│  CHECK    │───▶│    CACHE HIT?        │  │
│  │  Email   │    │  CACHE    │    │  Return instantly!   │  │
│  └──────────┘    └───────────┘    └──────────────────────┘  │
│                        │ Miss                                │
│                        ▼                                     │
│  ┌──────────────────────────────────────────────────────┐   │
│  │                 SMTP CONNECTION                       │   │
│  │  ┌──────┐ ┌──────┐ ┌─────────┐ ┌────────┐ ┌───────┐  │   │
│  │  │BANNER│▶│ EHLO │▶│STARTTLS │▶│MAIL FROM│▶│RCPT TO│  │   │
│  │  │ 220  │ │ 250  │ │   220   │ │   250   │ │  ???  │  │   │
│  │  └──────┘ └──────┘ └─────────┘ └────────┘ └───────┘  │   │
│  └──────────────────────────────────────────────────────┘   │
│                              │                               │
│                              ▼                               │
│  ┌──────────────────────────────────────────────────────┐   │
│  │                RESPONSE ANALYSIS                      │   │
│  │   250/251  ──────▶  ✅ VALID (Email Exists)          │   │
│  │   550-554  ──────▶  ❌ INVALID (Not Found)           │   │
│  │   450-452  ──────▶  ⚠️ RISKY (Rate Limited)          │   │
│  └──────────────────────────────────────────────────────┘   │
│                              │                               │
│                              ▼                               │
│  ┌──────────────────┐  ┌────────────┐  ┌────────────────┐   │
│  │   SAVE CACHE     │  │   LOG      │  │ RETURN RESULT  │   │
│  │ email_valid_cache│  │ check-Log/ │  │  to Client     │   │
│  └──────────────────┘  └────────────┘  └────────────────┘   │
│                                                              │
└─────────────────────────────────────────────────────────────┘
```

---

## 📁 Project Structure

```
📦 email-validator-php/
├── 📄 email-check-api.php       # Main API file
├── 📄 email_valid_cache.json    # Cache file (auto-created)
├── 📂 check-Log/                # Log directory
│   ├── 📂 verification/         # Successful verifications
│   └── 📂 error/                # Error logs
├── 📄 README.md                 # This file
├── 📄 LICENSE                   # MIT License
├── 📄 CONTRIBUTING.md           # Contribution guidelines
├── 📄 SECURITY.md               # Security policy
└── 📄 .gitignore                # Git ignore rules
```

---

## 📊 Logging

All verification results are stored in `check-Log/verification/`:

```json
{
    "log_type": "VERIFICATION",
    "timestamp": "2025-12-23 12:00:00",
    "email": "user@example.com",
    "result": {
        "status": "valid",
        "smtp_code": "250",
        "mx_server": "mail.example.com"
    },
    "confidence": 95,
    "verification_time_ms": 2345
}
```

---

## 🔒 Security

See [SECURITY.md](SECURITY.md) for:
- Rate limiting configuration
- API authentication
- IP whitelisting
- HTTPS setup

---

## ⚠️ Limitations

| Limitation | Solution |
|------------|----------|
| Port 25 blocked | Use VPS with port 25 access |
| Rate limiting | Cache reduces SMTP calls |
| Catch-all domains | Flagged with lower confidence (60%) |
| Greylisting | Auto-retry with backoff |

---

## 🤝 Contributing

Contributions welcome! See [CONTRIBUTING.md](CONTRIBUTING.md).

---

## 📄 License

MIT License - see [LICENSE](LICENSE).

---

## 📞 Support

- 🐛 [Report Bug](https://github.com/souravkr529/email-validator-php/issues)
- 💡 [Request Feature](https://github.com/souravkr529/email-validator-php/issues)
- ⭐ Star this repo if useful!

---

<div align="center">

**Made with ❤️ by [Sourav Kumar](https://github.com/souravkr529)**

</div>
