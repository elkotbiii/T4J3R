# Backup security and operations

## Required environment variables

- `BACKUP_ENCRYPTION_KEY`: required for creating new backups. Use a randomly generated secret with at least 32 bytes. Keep it only in Railway Variables or the deployment secret manager.
- `BACKUP_LEGACY_ENCRYPTION_KEY`: optional recovery-only key for older CBC backups. Keep it configured only while those backups still need to be restored. Never use it to encrypt new backups.

Do not commit either value or paste it into chat. The old encryption key existed in repository history; rotate to a fresh key before relying on new backups. If the previous key may have been exposed, treat old backups as potentially exposed and re-encrypt or retire them.

## Current behavior

- New backups use AES-256-GCM with a random 12-byte IV and 16-byte authentication tag.
- Restore accepts only the five known key/value tables plus metadata, checks the bot ID, requires every expected table, and validates every row before touching live tables.
- Restore stages all replacement tables, then performs one multi-table `RENAME TABLE`. The existing tables are not dropped before staging succeeds.
- Backup controls and restore uploads are restricted to the configured owner or a registered admin in that admin's private Telegram chat.
- Backup files are stored under `kilwa/backups`, with directory mode 0700 and file mode 0600. The app fails closed if it cannot verify those permissions.
- Retention keeps the newest 20 `backup_*.enc` files. Temporary restore uploads are excluded from retention.
- A successfully delivered backup file is removed from local storage after Telegram confirms delivery.
- Legacy CBC restore is unauthenticated by design. Use it only for trusted historical files and retire the legacy key when no longer needed.

## Deployment checklist

1. Set a fresh `BACKUP_ENCRYPTION_KEY` in Railway (at least 32 bytes).
2. Set `BACKUP_LEGACY_ENCRYPTION_KEY` only if historical CBC backups still need recovery.
3. Rotate any previously embedded backup or provider credentials that may remain in Git history.
4. Verify that the app's writable filesystem supports directory/file permissions 0700/0600.
5. Create a backup from the private admin panel and confirm Telegram receives the encrypted `.enc` file.
6. Test restoration against a separate test database before using restore on production.

No automatic backup scheduler or production restore is enabled by these changes. Do not add one without a separate operational decision.
