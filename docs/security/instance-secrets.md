# Instance secret rotation

Birkly stores connection and integration secrets in `settings/` using AES-256-CBC (`core/secret_box.php`). The instance key lives in `settings/security.json` as `encryption_key`, or you can set `BIRKLY_SECRETS_KEY` in the environment instead.

If an instance may have been running an older build that served settings to unauthenticated clients, rotate secrets after upgrading:

1. **Admin:** Settings → Security → **Replace encryption key** (confirm with `ROTATE_INSTANCE_SECRETS`).
2. **CLI:** From the install root, run `php core/cli/rotate-instance-encryption-key.php` (add `--no-feedback-relay` to skip relay secret regeneration). Docker: `docker exec <container> php /var/www/html/core/cli/rotate-instance-encryption-key.php` (adjust path).

Rotation generates a new `encryption_key`, re-encrypts every `secret_box` payload (`secrets_ciphertext` and `*_encrypted` fields), and by default issues a new `platform.feedback_relay_secret`. When `BIRKLY_SECRETS_KEY` is set, change that environment value and redeploy instead of using the in-app rotation.