# Per-site PHP and server security plan

## Implemented in this change

- Store the selected PHP version and memory limit on each application. A site editor can select an approved image or restore the template default.
- Deploy the WordPress 6.7.1 template using the selected Apache image and a read-only PHP configuration file. Keep the existing Compose project, database, and WordPress volume. Apply changes on the next deployment.
- Enforce site Basic Auth on the Nginx PHP handler and check that the requested script exists before passing it to PHP-FPM.

## Staging and release

1. Deploy the panel migration and frontend build to staging. Create two sites from the supported WordPress template. Save different PHP versions, deploy both, and verify each web runtime, memory limit and upload limit.
2. Change one site back to the template default. Confirm its database and uploads survive recreation and the second site retains its PHP version. Verify access control on a Laravel site with Basic Auth enabled after its Nginx configuration is regenerated.
3. Release the panel and migration. Existing WordPress sites opt in individually. Regenerate protected Laravel sites' Nginx configuration to distribute the authentication fix.

## Further platform and server work

- For each additional WordPress or WooCommerce template release, verify the exact web image tags and exercise installation, reapply, upgrade and rollback with persistent data before offering its version choices.
- For native Laravel hosting, inventory installed FPM services and PHP extensions on each server. Add version-specific installation, then bind the site's web pool, Composer, Artisan, workers and scheduled jobs to the same PHP version. Test two sites side by side and a failed service reload before rollout.
- Extend the security review to cross-team authorization for server operations, secret handling in deployment logs, and credential-file permissions on managed servers. Record findings and add regression coverage for each confirmed defect.
