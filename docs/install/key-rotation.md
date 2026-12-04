# Rotating APP_KEY

`APP_KEY` encrypts every stored secret: provider API tokens, SSH private keys, GitHub tokens,
environment variables, database passwords, backup credentials, notification webhooks and
two-factor secrets. Rotate it if it may have leaked (a copied `.env`, a former team member with
server access), and as routine hygiene.

Laravel can read values encrypted with an old key while `APP_PREVIOUS_KEYS` lists it, so the
panel keeps working during the rotation.

1. **Back up the database.** If something goes wrong, the old key and this backup restore
   everything.
2. **Make a new key:** `php artisan key:generate --show`. Keep the output; don't run
   `key:generate` without `--show`, which overwrites `.env` and loses the old key.
3. **Edit `.env`:** move the current `APP_KEY` value into `APP_PREVIOUS_KEYS` (comma-separated if
   there's already one there), and set `APP_KEY` to the new key.
4. **Deploy or reload** so PHP-FPM, Horizon and Reverb read the new values
   (`php artisan config:cache` if you cache config, then restart the workers).
5. **Check:** `php artisan upentra:reencrypt-secrets --dry-run`. It reports how many rows it
   would re-encrypt and names any row that can't be decrypted with either key.
6. **Re-encrypt:** `php artisan upentra:reencrypt-secrets`. It's safe to run again; rows already
   under the new key are simply re-saved.
7. **When it reports no failures, remove `APP_PREVIOUS_KEYS`** and reload again.

What to expect:

- Removing the previous key signs everyone out (sessions and remember-me cookies were encrypted
  with it).
- A row the command can't decrypt was already unreadable before the rotation (for example, data
  copied from another install). It is left as it is. Fix or delete it in the panel, for example by
  reconnecting the provider account or saving the variable again.
- The command never prints a secret, only model names and row IDs.

Future work: a separate key, or a KMS, for SSH private keys, so one leaked `APP_KEY` doesn't
expose root access to every server.
