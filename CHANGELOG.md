# Changelog

All notable changes to this project are documented here.

## [Unreleased]

### Changed
- `Client::sendEmail()` now always sends an `idempotency_key`: when the caller passes `null` or an empty string, a UUID v4 is generated once per call and reused on every automatic retry, so a retried `POST /v1/send` cannot produce a duplicate email. A caller-supplied key is sent unchanged. `track`, `identify` and the other methods are unchanged. 409 `idempotency_in_progress` and 422 `idempotency_key_reused` are not retried.
