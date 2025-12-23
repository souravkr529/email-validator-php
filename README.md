<div align="center">

# 📧 Email Verification API

### Real-time SMTP Email Validation Service

[![PHP Version](https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![License](https://img.shields.io/badge/License-MIT-green?style=for-the-badge)](LICENSE)
[![PRs Welcome](https://img.shields.io/badge/PRs-welcome-brightgreen?style=for-the-badge)](CONTRIBUTING.md)
[![GitHub Stars](https://img.shields.io/github/stars/souravkr529/email-validator-php?style=for-the-badge&logo=github)](https://github.com/souravkr529/email-validator-php/stargazers)

**Verify if an email address exists with a single API call using real SMTP verification.**

[Features](#-features) •
[Installation](#-installation) •
[Usage](#-usage) •
[API Reference](#-api-reference) •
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
- ✅ **Detailed Logging** - Full SMTP transcript logs

</td>
<td>

### ⚡ Performance
- 🚀 **Fast Response** - 2-5 seconds per check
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

### Production Deployment

```bash
# Apache - Place in web root
cp email-check-api.php /var/www/html/

# Nginx - Configure PHP-FPM
# Ensure your server block points to the API file
```

---

## 🚀 Usage

### Basic Request

```bash
# GET Request
curl "https://your-server.com/email-check-api.php?email=john@example.com"

# POST Request
curl -X POST \
  -H "Content-Type: application/json" \
  -d '{"email": "john@example.com"}' \
  "https://your-server.com/email-check-api.php"
```

### Response Example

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
    "verification_time_ms": 2345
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

### Response Status Codes

| Status | SMTP Code | Meaning | Confidence |
|--------|-----------|---------|------------|
| `valid` | 250/251 | ✅ Email exists | 95% |
| `invalid` | 550-554 | ❌ Email doesn't exist | 0% |
| `risky` | 450-452 | ⚠️ Rate limited, likely exists | 65% |
| `unknown` | - | ❓ Couldn't verify | 30% |

### Error Response

```json
{
    "status": "error",
    "error": "Missing required parameter: email",
    "usage": {
        "method": "GET or POST",
        "parameters": {
            "email": "(required) Email address to verify",
            "check_catch_all": "(optional) Check if domain is catch-all",
            "verbose": "(optional) Include SMTP transcript"
        },
        "example": "GET /email-check-api.php?email=john@example.com"
    }
}
```

---

## 🔧 How It Works

### SMTP Verification Flow

```mermaid
sequenceDiagram
    participant Client
    participant API
    participant DNS
    participant MX as Mail Server

    Client->>API: GET /email-check-api.php?email=john@example.com
    API->>DNS: Query MX records for example.com
    DNS-->>API: Return MX: mail.example.com
    
    API->>MX: Connect to port 25
    MX-->>API: 220 Ready
    
    API->>MX: EHLO verify.example.com
    MX-->>API: 250 OK
    
    API->>MX: STARTTLS
    MX-->>API: 220 Ready for TLS
    
    API->>MX: MAIL FROM:<verify@verify.example.com>
    MX-->>API: 250 Sender OK
    
    API->>MX: RCPT TO:<john@example.com>
    MX-->>API: 250 Recipient OK ✅
    
    API->>MX: QUIT
    API-->>Client: {"status": "valid", "confidence": 95}
```

### Verification Process

```
┌─────────────────────────────────────────────────────────────┐
│                    EMAIL VERIFICATION FLOW                   │
├─────────────────────────────────────────────────────────────┤
│                                                              │
│  ┌──────────┐    ┌───────────┐    ┌──────────────────────┐  │
│  │  INPUT   │───▶│  VALIDATE │───▶│    DNS MX LOOKUP     │  │
│  │  Email   │    │  Format   │    │  Get Mail Servers    │  │
│  └──────────┘    └───────────┘    └──────────────────────┘  │
│                                              │               │
│                                              ▼               │
│  ┌──────────────────────────────────────────────────────┐   │
│  │                 SMTP CONNECTION                       │   │
│  │  ┌──────┐ ┌──────┐ ┌─────────┐ ┌────────┐ ┌───────┐  │   │
│  │  │BANNER│▶│ EHLO │▶│STARTTLS │▶│MAIL FROM│▶│RCPT TO│  │   │
│  │  │ 220  │ │ 250  │ │   220   │ │   250   │ │  ???  │  │   │
│  │  └──────┘ └──────┘ └─────────┘ └────────┘ └───────┘  │   │
│  └──────────────────────────────────────────────────────┘   │
│                                              │               │
│                                              ▼               │
│  ┌──────────────────────────────────────────────────────┐   │
│  │                RESPONSE ANALYSIS                      │   │
│  │                                                       │   │
│  │   250/251  ──────▶  ✅ VALID (Email Exists)          │   │
│  │   550-554  ──────▶  ❌ INVALID (Not Found)           │   │
│  │   450-452  ──────▶  ⚠️ RISKY (Rate Limited)          │   │
│  │   Other    ──────▶  ❓ UNKNOWN                       │   │
│  │                                                       │   │
│  └──────────────────────────────────────────────────────┘   │
│                                              │               │
│                                              ▼               │
│  ┌──────────────────────────────────────────────────────┐   │
│  │               CATCH-ALL DETECTION                     │   │
│  │                                                       │   │
│  │   If VALID, test random email to detect catch-all    │   │
│  │   domains that accept ALL emails                     │   │
│  │                                                       │   │
│  └──────────────────────────────────────────────────────┘   │
│                                              │               │
│                                              ▼               │
│  ┌───────────────────┐    ┌─────────────────────────────┐   │
│  │   RETURN RESULT   │    │         LOG RESULT          │   │
│  │   to Client       │    │    check-Log/verification/  │   │
│  └───────────────────┘    └─────────────────────────────┘   │
│                                                              │
└─────────────────────────────────────────────────────────────┘
```

### SMTP Response Codes Explained

| Code | Category | Description |
|------|----------|-------------|
| **2xx** | Success | Command completed successfully |
| **250** | OK | Requested action completed |
| **251** | Forward | User not local, message will be forwarded |
| **4xx** | Temporary | Try again later |
| **450** | Busy | Mailbox unavailable (try later) |
| **451** | Error | Local error in processing |
| **452** | Full | Insufficient storage |
| **5xx** | Permanent | Command failed permanently |
| **550** | Not Found | Mailbox doesn't exist |
| **551** | Not Local | User not local |
| **552** | Storage | Exceeded storage allocation |
| **553** | Invalid | Mailbox name not allowed |
| **554** | Failed | Transaction failed |

---

## 📁 Project Structure

```
📦 email-validator-php/
├── 📄 email-check-api.php    # Main API file
├── 📂 check-Log/             # Log directory
│   ├── 📂 verification/      # Successful verifications
│   │   └── 📄 timestamp_email.json
│   └── 📂 error/             # Error logs
│       └── 📄 timestamp_type.json
├── 📄 README.md              # This file
├── 📄 LICENSE                # MIT License
├── 📄 CONTRIBUTING.md        # Contribution guidelines
├── 📄 SECURITY.md            # Security policy
└── 📄 .gitignore             # Git ignore rules
```

---

## 📊 Logging

All verification results are stored in the `check-Log/` directory:

### Log File Structure

```json
{
    "log_type": "VERIFICATION",
    "timestamp": "2025-12-23 12:00:00",
    "email": "user@example.com",
    "domain": "example.com",
    "result": {
        "status": "valid",
        "smtp_code": "250",
        "smtp_response": "250 2.1.5 Recipient OK",
        "mx_server": "mail.example.com",
        "message": "Mailbox exists"
    },
    "is_catch_all": false,
    "confidence": 95,
    "verification_time_ms": 2345,
    "transcript": [
        {"step": "begin", "email": "user@example.com"},
        {"step": "mx_lookup", "mx_servers": ["mail.example.com"]},
        {"step": "connect", "mx": "mail.example.com"},
        {"step": "banner", "response": "220 Ready"},
        {"step": "ehlo", "response": "250 OK"},
        {"step": "mail_from", "response": "250 Sender OK"},
        {"step": "rcpt_to", "response": "250 Recipient OK"},
        {"step": "result", "status": "valid"}
    ],
    "client_ip": "192.168.1.1"
}
```

---

## 🔒 Security Considerations

### Best Practices

1. **Rate Limiting** - Implement rate limiting to prevent abuse
2. **API Keys** - Add authentication for production use
3. **IP Whitelisting** - Restrict access to trusted IPs
4. **HTTPS** - Always use SSL/TLS in production
5. **Log Rotation** - Implement log cleanup to prevent disk overflow

### Example: Rate Limiting with Nginx

```nginx
limit_req_zone $binary_remote_addr zone=email_api:10m rate=10r/m;

location /email-check-api.php {
    limit_req zone=email_api burst=5 nodelay;
    # ... rest of config
}
```

---

## ⚠️ Limitations

| Limitation | Description |
|------------|-------------|
| **Port 25 Block** | Some hosting providers block outbound port 25 |
| **Rate Limiting** | Mail servers may rate-limit verification requests |
| **Catch-All Domains** | Cannot verify specific mailbox on catch-all domains |
| **Greylisting** | Some servers temporarily reject first connection |
| **Firewalls** | Corporate firewalls may block SMTP connections |

### Solutions

- Use a VPS or dedicated server with port 25 access
- Implement exponential backoff for rate limiting
- Flag catch-all domains for manual review
- Add retry logic for greylisted servers

---

## 🤝 Contributing

Contributions are welcome! Please read [CONTRIBUTING.md](CONTRIBUTING.md) for details.

### Quick Contribution Guide

1. Fork the repository
2. Create your feature branch (`git checkout -b feature/amazing-feature`)
3. Commit your changes (`git commit -m 'Add amazing feature'`)
4. Push to the branch (`git push origin feature/amazing-feature`)
5. Open a Pull Request

---

## 📄 License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.

---

## 🙏 Acknowledgments

- SMTP protocol specification ([RFC 5321](https://tools.ietf.org/html/rfc5321))
- Email address specification ([RFC 5322](https://tools.ietf.org/html/rfc5322))

---

## 📞 Support

- 🐛 [Report Bug](https://github.com/souravkr529/eMail-Finder/issues)
- 💡 [Request Feature](https://github.com/souravkr529/eMail-Finder/issues)
- ⭐ [Star this repo](https://github.com/souravkr529/eMail-Finder) if you find it useful!

---

<div align="center">

**Made with ❤️ by [Sourav Kumar](https://github.com/souravkr529)**

If this project helped you, consider giving it a ⭐!

</div>
