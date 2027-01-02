# Wallet Provider Integration Contract

This document defines the security boundary for enabling automatic USD deposits.
Until the provider-specific checks below are implemented and covered by integration
tests, deposits remain manual-review only. A user-supplied screenshot or TXID is
not proof of payment and must never trigger an automatic credit.

## Shared invariants

- Store money as integer USD cents; never use floating-point arithmetic for credits.
- Keep provider event IDs and transaction IDs unique in the database.
- A verified provider payment must map to exactly one pending deposit. The wallet
  ledger credit occurs only after explicit admin approval, atomically with the
  deposit status transition.
- Repeated webhook delivery and Telegram status checks are expected. They must not
  create duplicate deposits or duplicate ledger credits.
- Reject amount, currency, recipient, merchant reference, or network mismatches.
- Do not credit from a browser redirect, client callback, screenshot, or user-entered
  reference alone.
- Keep provider credentials and API keys in Railway environment variables. Never
  commit secrets or request them in chat.
- A failed or ambiguous provider lookup leaves the deposit pending; never guess.

## CIB / SATIM hosted checkout

- Create a local `wallet_chargily_checkouts` intent with a unique `order_id` before
  calling the provider. Include that exact order ID in checkout metadata.
- Authenticate the raw webhook body with the provider HMAC signature, then retrieve
  the checkout server-to-server. Match the checkout ID, paid status, DZD currency,
  exact DZD amount, payment method when returned, and local order metadata.
- A webhook may arrive before the Telegram request stores the provider checkout ID.
  Match the already-persisted intent by the provider-verified `metadata.order_id`,
  attach the checkout ID in the same transaction, and make the later Telegram attach
  operation idempotent for that exact checkout.
- In one database transaction, create exactly one `wallet_deposits` row in `pending`
  state and set the provider checkout to `payment_received`, linked by `deposit_id`.
  The checkout ID is the unique payment reference and the deposit idempotency key is
  deterministic. An unknown local intent returns a retryable response; never
  acknowledge an unprocessed paid event as successful.
- The webhook never changes `wallet_accounts` or `wallet_ledger`. Admin approval
  locks the pending deposit and linked checkout, verifies the exact user, amount,
  payment reference, and `payment_received` state, then credits the wallet and marks
  both records approved in one transaction. Admin rejection marks the deposit and
  checkout rejected without credit.
- Browser success/cancel redirects are informational only. They do not verify or
  settle a payment. The Telegram customer message and admin queue are emitted only
  after the pending deposit is durably recorded.
- Integration tests inject a provider-verified fixture to cover early webhook delivery,
  duplicate delivery, payment-method mismatch, approval exactly once, and rejection.
  No live payment or provider sandbox checkout is implied by these tests.

## Binance Pay merchant webhook

Official documentation:
- Webhook common rules:
  https://developers.binance.info/en/docs/products/binance-pay-merchant/webhook-common
- Order notification:
  https://developers.binance.info/en/docs/products/binance-pay-merchant/order-notification

Implementation requirements:

1. Create a unique merchant trade number for each deposit intent and persist it
   before calling Binance Pay.
2. Verify the raw request body signature before parsing or trusting any payload.
   The signed payload is timestamp + LF + nonce + LF + raw body + LF; verify
   RSA/SHA-256 using OpenSSL.
3. Prefer `BinancePay-Certificate-SN-New` and `BinancePay-Signature-New`.
   Fetch certificates from `POST /binancepay/openapi/certificates-new`, select
   the public key by exact `certSerial`, cache the map, refresh at least daily,
   and never hard-code a certificate. If a new signature header is present and
   fails, reject; do not fall back to the deprecated signature.
4. Validate timestamp freshness, nonce shape, `bizType=PAY`,
   `bizStatus=PAY_SUCCESS`, and the nested `data` JSON.
5. Match `merchantTradeNo` to the stored deposit intent. Verify exact expected
   currency and the paid amount against the expected amount and permitted
   tolerance. Persist `bizIdStr` / `transactionId` as provider identifiers.
6. The webhook durably records and reconciles the verified provider event with
   the local order intent; it does not create a wallet deposit or credit. The
   Telegram status-check path queries the same merchant order, verifies PAID plus
   exact USDT amount and transaction ID, then creates and links one pending wallet
   deposit. An administrator must approve that deposit before any ledger credit.
7. Respond HTTP 200 with `{"returnCode":"SUCCESS","returnMessage":null}`
   only after the event has been safely recorded or recognized as a duplicate.
   Return failure for invalid/unprocessed events so legitimate retries can occur.

Do not enable this path until merchant API credentials, account permissions,
webhook URL, certificate refresh, replay protection, and sandbox/live test cases
are configured and verified.

## USDT TRC-20 deposits on TRON

Official documentation:
- TRC-20 account transfer history:
  https://developers.tron.network/reference/get-trc20-transaction-info-by-account-address
- TRC-20 contract event history:
  https://developers.tron.network/reference/get-events-by-contract-address
- TRON confirmation semantics:
  https://developers.tron.network/docs/confirmation-semantics

Implementation requirements:

1. Configure the receiving Base58 address as `USDT_TRC20_ADDRESS` and a TronGrid API key as `TRONGRID_API_KEY` in Railway. The scanner talks only to the official mainnet host `https://api.trongrid.io` and uses TLS verification.
2. For event-level identity, query the official USDT contract event endpoint:
   `GET /v1/contracts/{USDT_CONTRACT}/events?event_name=Transfer&only_confirmed=true&limit=200`.
   Filter the returned `result._to` against the configured receiving address.
   Paginate with `meta.fingerprint` while keeping all other query parameters
   unchanged. Do not infer an event index from account transfer history: the
   contract-event endpoint explicitly supplies `event_index`.
3. Accept only `Transfer` events emitted by the exact mainnet USDT contract
   `TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t`, addressed to the configured receiver.
   Ignore other contracts, approvals, outgoing transfers, and unconfirmed events.
4. Parse `result._value` as a decimal integer string in six-decimal token base
   units. Never use PHP float. The current USD wallet is cent-denominated, so
   reject token amounts that cannot be represented exactly in integer cents.
5. Event identity is the combination of transaction ID, event index, and
   contract address. Persist the raw event, normalized sender/recipient, base
   units, integer cents, block metadata, and payload hash under unique database
   constraints. A repeated identical event is idempotent; the same event
   identity with changed normalized data is a conflict for manual review.
6. TronGrid's confirmed-only index is useful for discovery, but indexed history
   is not itself the final consensus record. Before any settlement, verify the
   transaction receipt and successful execution against solidified
   `/walletsolidity` state. An absent indexer record, API error, missing receipt,
   or ambiguous result remains pending.
7. Current DEV implementation adds the event inbox, strict parser, confirmed-only event-page client, and solidified receipt client. New events start as `awaiting_receipt`; only a matching solidified receipt advances an event to `pending_review`. Receipt mismatches are quarantined as `review_required`; a missing receipt remains eligible for retry. These helpers do not create a wallet deposit, debit, or credit. A bounded CLI scanner is now available as `php tron_usdt_scan.php --max-pages=3 --max-receipts=40`. It uses a database advisory lock to prevent overlapping runs, persists the TronGrid pagination fingerprint only after a page has been stored, keeps min/max timestamps fixed while continuing a paginated window, and resumes completed windows from a ten-minute overlap watermark to catch indexer lag and same-timestamp events. Event identity deduplication makes the overlap safe. It retries missing solidified receipts on later runs, with a one-minute per-event retry delay so temporarily unavailable early receipts cannot monopolize the bounded retry batch or starve newer events. After receipt verification, it links a transfer to one pending TRC20 deposit only when the TXID, configured receiving address, unique event count in the transaction, and exact actual USD-cent amount match. If the customer submits the TXID after the event was scanned, later runs retry unmatched verified events. Unmatched events are timestamped and retried no more than once per minute, oldest-due-first, so old transfers without a submitted deposit request cannot monopolize the bounded matching batch. Amount mismatches and ambiguous transactions remain visible for manual review. Admin approval independently requires the linked verified event for that exact deposit; no scanner path credits the wallet. The Telegram deposit flow accepts a 64-character hexadecimal TRON TXID, normalizes uppercase and an optional `0x` prefix, and rejects malformed identifiers before creating the request. Tune the bounds for a scheduled task only after setting `TRONGRID_API_KEY` and `USDT_TRC20_ADDRESS` in the host environment. The first activation starts with a recent ten-minute lookback instead of crawling the full historical contract archive. It is not automatically scheduled or enabled by deployment.

No scheduled polling or automatic settlement is enabled yet.

## Rollout gates

- Unit tests for signature construction, invalid signatures, stale timestamps,
  unknown certificates, malformed payloads, amount/currency mismatches, and
  replayed events.
- MySQL integration tests for duplicate webhook delivery, one pending deposit,
  no pre-approval credit, and exactly one ledger credit after admin approval.
- TRON tests for wrong contract, wrong recipient, unconfirmed transfer, duplicate
  event, decimal precision, and multiple logs in one transaction.
- Provider sandbox tests and operational logs with secrets and personal data
  redacted.
- Explicit admin enablement only after all gates pass. No production auto-credit
  before approval.


## Current webhook inbox implementation (DEV only)

- Public PHP endpoint: `/binance_pay_webhook.php` (POST).
- Telegram's `WEBHOOK_SECRET` gate is not applied to this separate endpoint.
- The endpoint verifies the signed raw body, checks the event envelope and payment fields, and stores the exact raw payload in `binance_pay_webhook_events`.
- Event identity is a SHA-256 key over provider, merchant trade number, transaction ID, and event status (not certificate serial, so certificate rotation does not duplicate a payment). Repeated identical events are acknowledged only after the existing stored payload hash matches; a conflicting payload is rejected.
- The endpoint responds with provider success only after durable database storage and local order reconciliation. It never creates a `wallet_deposits` row and never changes `wallet_accounts` or `wallet_ledger`; the Telegram Query Order status-check path creates and links the pending deposit after an exact paid-order match.
- Configure `BINANCE_PAY_ID` (merchant display/account ID), `BINANCE_PAY_API_KEY` (merchant API identity key), `BINANCE_PAY_SECRET_KEY`, and `BINANCE_PAY_WEBHOOK_URL` (the public HTTPS endpoint ending in `/binance_pay_webhook.php`) only in Railway Variables. `BINANCE_PAY_INSTRUCTIONS` is optional customer-facing guidance. The endpoint fetches both the new certificate list (`/binancepay/openapi/certificates-new`) and the legacy list (`/binancepay/openapi/certificates`) using signed HMAC-SHA512 API requests; it selects certificates by exact serial and stores them in a MySQL cache. The new list may legitimately be empty until Binance enables the new webhook certificate. Cache refresh is daily, with unknown-serial refresh throttled to at most once per minute.
- A signed USDT Create Order v3 client is implemented in `binance_pay_create_usdt_order()`, with a signed Query Order v2 helper in `binance_pay_query_order()`. It creates a 2-decimal order from integer cents, uses a unique alphanumeric merchant trade number, and validates the returned USDT amount, prepay ID, and official Binance checkout host. Telegram now creates and presents the checkout link after the user enters an amount; uncertain create outcomes retain the same trade number and never silently create a second order.
- A local `binance_pay_orders` intent table binds each merchant trade number to exactly one user and integer-cent amount. Verified webhook events and Telegram Query Order results are reconciled against that intent, the USDT currency, exact amount, and a transaction ID that cannot be reused across orders. A successful status check creates one pending `wallet_deposits` row and links it back to the provider order; repeated checks return the same deposit. Amount mismatches, unknown trade numbers, and reused transaction IDs are marked for manual review; `PAY_CLOSED` is not treated as payment.
- Telegram's deposit conversation is wired to create a Binance checkout link, let the user re-check the same order through Query Order v2, and create a pending wallet deposit only after an exact paid-order match. The admin queue receives a text-only Binance payment notification; the synthetic proof marker is never sent as a Telegram photo. The wallet remains uncredited until an administrator approves the pending deposit. Certificate retrieval uses the documented API signature and TLS verification, but the cache still needs operational monitoring and concurrency hardening before production. Keep live payment methods disabled until merchant credentials, webhook delivery, and sandbox/live tests are independently verified.
- Configure Binance's notification URL to the deployed HTTPS URL ending in `/binance_pay_webhook.php`. Keep the existing Telegram webhook pointed at `/Khadamti.php`.


## Binance Pay refund notifications and reconciliation

Binance Pay refund callbacks are separate from payment callbacks. The webhook accepts only
verified `PAY_REFUND` events with final `REFUND_SUCCESS` or `REFUND_REJECTED` statuses.
The signed payload is stored in the durable webhook inbox using an idempotency key that
includes the event type, merchant trade number, refund request ID, and final status.

For `REFUND_SUCCESS`, the handler validates the original merchant trade number, USDT
currency, Binance `prepayId`, original order amount, refund amount, and cumulative
refunded amount. A valid partial or full refund marks the provider order
`review_required`. The handler also compares the webhook's top-level
`data.totalFee` with `refundInfo.orderAmount` and the locally stored order
amount; any disagreement fails closed into manual review. A rejected refund
is retained in the inbox as `refund_rejected` and does not freeze the payment by itself.

Binance documents `refundInfo` as optional on refund notifications. A final
`REFUND_REJECTED` callback without that object is still durably stored and
acknowledged idempotently using the original prepay identifier; it does not
change the local payment order. A `REFUND_SUCCESS` callback without the
required refund details is rejected for retry/manual investigation.

The refund callback never credits or debits the customer wallet. If the linked deposit is
still pending, the normal approval path refuses it because the provider order is no longer
in `payment_received`. If the deposit was already approved before a later refund, the
wallet ledger is not silently rewritten: the order appears in the administrator's
`/walletadmin` manual-review queue with its linked deposit and transaction reference.
An administrator must reconcile the returned funds and any customer spending using a
separate, auditable accounting action.

A webhook notification is not a substitute for periodic provider reconciliation. The
merchant should monitor the Binance order/refund status and investigate delayed, missing,
or conflicting callbacks. Live refund and sandbox behavior still require merchant
Sandbox credentials and a reachable HTTPS webhook endpoint.
