# Security Policy

## 🔒 Supported Versions

| Version | Supported          |
| ------- | ------------------ |
| 1.0.x   | :white_check_mark: |

## 🚨 Reporting a Vulnerability

We take security seriously. If you discover a security vulnerability, please follow these steps:

### Do NOT

- ❌ Open a public GitHub issue
- ❌ Disclose the vulnerability publicly before it's fixed

### Do

1. **Email us directly** at security@example.com (replace with your actual email)
2. **Include details**:
   - Type of vulnerability
   - Steps to reproduce
   - Potential impact
   - Suggested fix (if any)

### What to Expect

- **Acknowledgment** within 48 hours
- **Status update** within 7 days
- **Fix timeline** communicated based on severity

## 🛡️ Security Best Practices

When deploying this API, please follow these security recommendations:

### 1. Rate Limiting

```nginx
# Nginx rate limiting example
limit_req_zone $binary_remote_addr zone=email_api:10m rate=10r/m;

location /email-check-api.php {
    limit_req zone=email_api burst=5 nodelay;
}
```

### 2. IP Whitelisting

Only allow trusted IPs to access the API:

```nginx
location /email-check-api.php {
    allow 192.168.1.0/24;
    allow 10.0.0.0/8;
    deny all;
}
```

### 3. HTTPS Only

Always use SSL/TLS in production:

```nginx
server {
    listen 443 ssl;
    ssl_certificate /path/to/cert.pem;
    ssl_certificate_key /path/to/key.pem;
    
    # Redirect HTTP to HTTPS
    if ($scheme != "https") {
        return 301 https://$server_name$request_uri;
    }
}
```

### 4. API Authentication

Consider adding API key authentication:

```php
// Add to email-check-api.php
$apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
$validKeys = ['your-secret-key-here'];

if (!in_array($apiKey, $validKeys)) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}
```

### 5. Log Security

- Regularly rotate logs in `check-Log/`
- Don't expose log directory publicly
- Add `.htaccess` to prevent direct access:

```apache
# check-Log/.htaccess
Deny from all
```

### 6. Input Validation

The API already validates email format, but additional measures include:

- Sanitize all user inputs
- Use prepared statements if adding database
- Validate content-type headers

## 📊 Security Checklist

- [ ] Rate limiting implemented
- [ ] HTTPS enabled
- [ ] Logs directory protected
- [ ] IP whitelist (if applicable)
- [ ] Regular security updates
- [ ] Log rotation configured
- [ ] Firewall rules set

## 🔄 Updates

Security patches are released as soon as possible after vulnerability discovery. Always keep your installation up to date:

```bash
git pull origin main
```

---

Thank you for helping keep this project secure! 🙏
