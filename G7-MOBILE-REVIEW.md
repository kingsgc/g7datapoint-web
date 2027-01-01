# G7DataPoint mobile + Xixapay integration review

**Review branch only — do not deploy directly to production.** Based on web commit 03dc68336d474a6857a83df621fd50057deb2670 and mobile commit 3fc5d2b823571d96f92afd6b6c4de389c6f42624.

## Candidate changes
- Expo uses /api/mobile/v1 and expiring scoped Sanctum bearer tokens. Profile, balance, history, notifications, registration, data plans, account generation, PIN verification, wallet transfer, and bank payout endpoints are defined.
- Mobile passwords/tokens are no longer kept in AsyncStorage. A fresh login is needed on cold launch; PIN/biometric-only login and biometric payments are disabled until secure native storage and server-side authorization are implemented.
- Permanent Xixapay accounts require verified customer BVN/NIN. Provider keys remain on the server. Monnify auto-provisioning is disabled pending individual-KYC repair.
- Funding webhook validates raw-body HMAC, successful event, amount, ownership, and unique event reference. Unrecorded existing dynamic accounts require manual reconciliation; new dynamic accounts are recorded.
- Payouts require verified recipient, PIN, KYC, daily limit and fee-inclusive balance; reserve funds transactionally and preserve ambiguous outcomes as pending. Payout execution is opt-in (XIXAPAY_PAYOUTS_ENABLED=false by default). Provider payout/status contract must be confirmed before enabling.
- Wallet-to-wallet transfer uses ordered balance locks and the existing app's ₦50 fee. Verify the fee policy and implement fee-revenue accounting before deployment.
- Unported features deliberately report unavailable: airtime, data purchase, electricity, cable, exam, recharge/data PINs, KYC UI, push registration, settings updates, recovery, upgrades and other legacy routes need integration work and tests.
- Legacy website SPA is prebuilt without editable React source; existing withdrawal form must be updated to supply verified account name, PIN and stable reference. Do not enable payouts until then.
- Auto-refund cron disabled for unresolved bill purchases; reconcile against provider first. The old artisan command must not be invoked until reviewed.

## Staging release gates
1. Obtain backed-up sanitized existing MySQL schema. Public migrations create users but models target user; domain tables are missing. Do not run migrations on production blindly.
2. composer install; php artisan migrate:status; php artisan migrate in staging; php artisan route:list --path=api/mobile/v1; php artisan test; syntax check changed PHP.
3. npm ci; npx tsc --noEmit; npm run lint; build Expo Android/iOS using EXPO_PUBLIC_API_URL pointing to staging.
4. Sandbox funding tests: bad signature, failed event, duplicate reference, concurrent replay, incorrect beneficiary, expired dynamic account. Confirm history and single credit; no negative credit.
5. Test payouts, retries, insufficient funds, fee quote, network loss and provider status queries. Complete provider reconciliation/admin tools before enabling real payouts.
6. Complete KYC/onboarding, privacy-safe identity storage, password reset, secure mobile key storage, biller contracts, authentication of every provider webhook, and admin permissions. Audit legacy invoice endpoints and ownership, token expiry, access control, and purchase debit/refund race conditions. Keep secrets out of GitHub.
7. Deploy only after staging acceptance, provider approval, incident procedures and rollback plan.

## Provider references
- https://documentation.xixapay.com/service/virtual-account/create-virtual-account
- https://documentation.xixapay.com/service/webhook/virtual-dynamic-account-webhook
- https://documentation.xixapay.com/authentication/authentication-guide

## Verification limitations
Environment has Node but not PHP, Composer, MySQL, mobile SDK or installed project dependencies. No live provider credentials were used and no money was transferred. Static source review is not production acceptance.
