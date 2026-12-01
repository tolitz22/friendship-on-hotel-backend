# Railway bucket compatibility — room type pictures

Default: `PMS_ROOM_TYPE_PHOTO_STORAGE=database`. Existing database pictures remain readable in either write mode. The room catalogue contains hashes only; the existing authenticated picture endpoint serves private image bytes in the current JSON format. No frontend secrets or public bucket access are required.

## Before enabling a real bucket

1. Run `composer require league/flysystem-aws-s3-v3:^3.0 --with-all-dependencies` in the backend repository, commit the resulting composer.json and composer.lock, then deploy.
2. Create a Railway private Storage Bucket. Reference its credentials from the backend service variables (replace `HotelMedia` with the bucket's display name).
3. Apply migrations with `php artisan migrate --force`. Initially leave database mode enabled and verify the app is healthy.
4. Set these backend variables and redeploy:

```dotenv
AWS_ACCESS_KEY_ID=${{HotelMedia.ACCESS_KEY_ID}}
AWS_SECRET_ACCESS_KEY=${{HotelMedia.SECRET_ACCESS_KEY}}
AWS_DEFAULT_REGION=${{HotelMedia.REGION}}
AWS_BUCKET=${{HotelMedia.BUCKET}}
AWS_ENDPOINT=${{HotelMedia.ENDPOINT}}
AWS_USE_PATH_STYLE_ENDPOINT=false
PMS_ROOM_TYPE_PHOTO_STORAGE=bucket
```

Railway generally uses virtual-hosted URLs; set path style true only if the bucket credentials indicate path-style access. Keep `FILESYSTEM_DISK` unchanged. Do not add bucket credentials to Vite variables. If Laravel caches config, rebuild that cache on deploy.

## Acceptance on Client Demo

Upload a picture; verify it loads in the room type settings and new booking. Replace it and confirm the previous version is no longer displayed. Remove it and confirm the default icon. Verify a legacy database picture still loads, and try the image endpoint from a different hotel. Simulate an unavailable bucket and ensure no successful replacement is reported.

New/changed pictures use private object storage in bucket mode. Existing pictures stay in the database until replaced or explicitly migrated; there is no bulk migration in this change. Switching write mode back to database does not move objects back, so retain the bucket credentials. Immutable object keys protect previous pictures from failed replacements; old keys are cleaned after database commit. Failed transactions or failed object deletion can leave orphan objects, so reconcile object listings against database references before any manual cleanup. Never configure an expiration rule for currently referenced photos.

This change covers room type pictures only; hotel logos and staff attachments continue to use their existing storage.
