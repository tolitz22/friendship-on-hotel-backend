# API route modules

`routes/api.php` composes API v1 route modules in their original registration order. The existing API prefix is configured in `bootstrap/app.php`.

- `auth/`: public authentication and authenticated account/session endpoints.
- `platform/`: authenticated platform management and impersonation.
- `hotel/`: endpoints inheriting `hotel.member` and staff authentication.
- `hotel/admin/`: additionally inherit `hotel.admin`.
- `health-integrations.php`: health and signed integration webhooks.
- `public-booking.php`: reserved for unauthenticated guest booking endpoints. No routes are exposed yet. Add hotel publishing checks, tenant isolation, explicit rate limits and guest-safe responses before registering endpoints.

Do not load domain files independently or add a second API prefix. Keep route ordering and existing permissions intact. When changing routes, compare `php artisan route:list --path=api --json` before and after; run the API authorization and booking suites, and verify `php artisan route:cache` succeeds.
