# Cloudflare API fixtures

Realistic Cloudflare v4 API envelopes used by `tests/phpunit/includes/class-cf-mock.php`
(PHPUnit) and `tests/codebox/cf-api-mock/cf-api-mock.php` (wp-codebox runtime).

Well-known values (also exposed as `CF_Mock::*` constants):

| Constant | Value |
|---|---|
| `ACCOUNT_ID` | `023e105f4ecef8ad9ca31a8372d0c353` |
| `CUSTOMER_CODE` | `f33zs165nr7gyfy4` |
| `UID_READY` | `ea95132c15732412d22c1476fa83f27a` (video-ready.json) |
| `UID_PROCESSING` | `6b9e68b07dfee8cc2d116e4c51d6a957` (video-processing.json) |
| `UID_CLIP` | `3f7c2a9b8e1d4c6f0a5b7e9d1c3f5a7b` (clip.json) |
| `UID_DIRECT` | `9a8b7c6d5e4f3a2b1c0d9e8f7a6b5c4d` (direct-upload.json) |
| `UID_TUS` | `d0c1e2f3a4b5c6d7e8f9a0b1c2d3e4f5` (tus creation) |

`signing-key.json` contains a throwaway 2048-bit RSA key generated only for these
tests (base64-encoded PEM, exactly as Cloudflare returns it). It has no value
outside the test suite.
