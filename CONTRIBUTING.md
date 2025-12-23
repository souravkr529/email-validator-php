# Contributing to Email Verification API

First off, thank you for considering contributing to Email Verification API! 🎉

## 📋 Table of Contents

- [Code of Conduct](#code-of-conduct)
- [How Can I Contribute?](#how-can-i-contribute)
- [Development Setup](#development-setup)
- [Pull Request Process](#pull-request-process)
- [Style Guidelines](#style-guidelines)

## 📜 Code of Conduct

This project and everyone participating in it is governed by our commitment to providing a welcoming and inclusive environment. By participating, you are expected to uphold this standard.

## 🤔 How Can I Contribute?

### 🐛 Reporting Bugs

Before creating bug reports, please check existing issues. When creating a bug report, include:

- **Clear title** describing the issue
- **Steps to reproduce** the behavior
- **Expected behavior** vs actual behavior
- **PHP version** and server environment
- **Error logs** from `check-Log/error/` if available

### 💡 Suggesting Features

Feature suggestions are welcome! Please include:

- **Use case** - Why is this feature needed?
- **Proposed solution** - How should it work?
- **Alternatives considered** - Other approaches you've thought about

### 🔧 Pull Requests

1. Fork the repository
2. Create a feature branch from `main`
3. Make your changes
4. Test thoroughly
5. Submit a pull request

## 🛠️ Development Setup

### Prerequisites

- PHP 7.4 or higher
- Git
- A text editor or IDE

### Local Setup

```bash
# Clone your fork
git clone https://github.com/YOUR_USERNAME/eMail-Finder.git
cd eMail-Finder

# Start development server
php -S localhost:8080

# Test the API
curl "http://localhost:8080/email-check-api.php?email=test@example.com"
```

### Running Tests

```bash
# Test valid email
curl "http://localhost:8080/email-check-api.php?email=info@google.com"

# Test invalid email
curl "http://localhost:8080/email-check-api.php?email=nonexistent@example.com"

# Test with verbose output
curl "http://localhost:8080/email-check-api.php?email=test@example.com&verbose=true"
```

## 📝 Pull Request Process

1. **Update documentation** if you're changing functionality
2. **Follow code style** guidelines below
3. **Test your changes** with multiple email addresses
4. **Update README** if adding new features
5. **Describe your changes** clearly in the PR description

### PR Title Format

```
feat: Add new feature description
fix: Fix bug description
docs: Update documentation
refactor: Code improvement without changing functionality
```

## 🎨 Style Guidelines

### PHP Code Style

```php
// Use meaningful variable names
$smtpResult = verify_email($email);

// Use snake_case for function names
function calculate_confidence($result) {
    // ...
}

// Add comments for complex logic
// Check if response indicates successful delivery
if (preg_match('/^25[01]/', $response)) {
    return 'valid';
}

// Use consistent indentation (4 spaces)
if ($condition) {
    // code
}
```

### Commit Messages

- Use present tense ("Add feature" not "Added feature")
- Use imperative mood ("Move cursor to..." not "Moves cursor to...")
- Keep first line under 72 characters
- Reference issues when relevant

### Example Good Commit

```
feat: Add retry logic for greylisted servers

- Implement exponential backoff for 4xx responses
- Add configurable max_retries parameter
- Log retry attempts in transcript

Fixes #123
```

## 🏷️ Issue Labels

| Label | Description |
|-------|-------------|
| `bug` | Something isn't working |
| `enhancement` | New feature request |
| `documentation` | Documentation improvements |
| `good first issue` | Good for newcomers |
| `help wanted` | Extra attention needed |

## ❓ Questions?

Feel free to open an issue with the `question` label if you have any questions!

---

Thank you for contributing! 🙏
