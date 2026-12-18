# Security policy

Please report vulnerabilities privately, through *Security > Report a vulnerability* on GitHub, not in a public issue.

Design choices worth knowing:

- HTTPS is mandatory towards Odoo and certificate checks cannot be disabled.
- The API key is encrypted in database with PrestaShop's `PhpEncryption` and never displayed or logged.
- E-mails and addresses are masked in logs, debug mode included.
- The cron URL is protected by a random token that can be regenerated.
