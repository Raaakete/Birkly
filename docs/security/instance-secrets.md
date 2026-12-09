# Instance secret rotation

Birkly stores connection and integration secrets in `settings/` using AES-256-CBC (`core/secret_box.php`). The instance key lives in `settings/security.json` as `encryption_key`, or you can set `BIRKLY_SECRETS_KEY` in the environment instead.

If an instance may have been running an older build that served settings to unauthenticated clients, rotate secrets after upgrading:

1. **Admin:** Settings → (advanced) **Rotate instance secrets** — POST `action=rotate_instance_secrets` with CSRF and `confirm: ROTATE_INSTANCE_SECRETS`. Optionally set `regenerate_feedback_relay: false` to keep the feedback relay secret.
2. **CLI:** From the install root, run `php scripts/rotate-instance-encryption-key.php` (add `--no-feedback-relay` to skip relay secret regeneration).

Rotation generates a new `encryption_key`, re-encrypts every `secret_box` payload (`secrets_ciphertext` and `*_encrypted` fields), and by default issues a new `platform.feedback_relay_secret`. When `BIRKLY_SECRETS_KEY` is set, change that environment value and redeploy instead of using the in-app rotation.