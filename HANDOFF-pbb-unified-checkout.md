# Handoff: Illegear – Public Bank Secure Acceptance → Unified Checkout migration

_Last updated: 2 Dec 2026_

## 1. Summary

- **Client:** Illegear (https://www.illegear.com). Their store runs on PrestaShop 1.7.
- **Our role:** payment integration vendor for Illegear.
- **Bank / processor:** Public Bank (PBB), which uses CyberSource.
- **Trigger:** the bank's "Kick start: Upgrading to Unified Checkout" guide. CyberSource Secure Acceptance is being retired, and all merchants must move to **Unified Checkout** by **31 May 2027**.
- **Scope:** Illegear has four PBB payment options today, each with its own Secure Acceptance profile and module:

  | Option | Module (current / planned) |
  | --- | --- |
  | Straight payment (Visa/Mastercard) | `pbb` |
  | 6-month 0% instalment | `pbb06` |
  | 12-month 0% instalment | `pbb12` |
  | 18-month 0% instalment | `pbb18` |

- **Plan:** build and test the **6-month (`pbb06`)** module first, then roll the same integration out to the other three.

> ⚠️ **Inconsistency to resolve:** the Scope of Work doc says **12 & 24 months**, but the bank email (and the client setup) says **12 & 18 months**, plus straight payment. Confirm which is right and update the SOW and quotation to match.

## 2. Status

| Item | Status |
| --- | --- |
| Reviewed the bank's migration guide | Done |
| Reviewed the `pbb06` code to estimate impact | Done (see §4) |
| Quotation to Illegear (6-month only) | Drafted: RM 6,000 = 40 h × RM 150/h (rate assumed), excl. SST. Doc: https://claude.ai/artifact/5vh39yJycGLJZcSbars6tQ |
| Scope of Work (no hours; covers 6/12/24) | Drafted. Doc: https://claude.ai/artifact/7g6rK8TRDfqEdmx3y6RAYZ |
| Prompt for Claude in VS Code to implement | Written (see §6) |
| Email to bank (22 questions, sandbox request) | Drafted and reformatted (sections A–F, Q1–22). Advised adding "I am the payment integration vendor for Illegear" and CC'ing Illegear's contact |
| Bank sandbox credentials | Received 3 Dec 2026 |
| Development | pbb06 works on the CyberSource sandbox in a real browser (see §8–§9). pbb, pbb12, pbb18 not started |

**Open follow-ups**
- The quotation covers the 6-month module only. It needs re-pricing for straight, 12 and 18 months (or 24, see warning above).
- The quotation still contains a full "Scope of work" section that duplicates the separate SOW doc. Consider removing it.
- Fill in the company and customer names in both docs before sending.

## 3. What changes (Secure Acceptance → Unified Checkout)

| | Secure Acceptance (today) | Unified Checkout (target) |
| --- | --- | --- |
| Start payment | HMAC-signed HTML form POST to `secureacceptance.cybersource.com/pay` | Server `POST` JSON to sessions API → capture context (JWT) |
| Endpoint | `https://[test]secureacceptance.cybersource.com/pay` | `https://api[test].cybersource.com/uc/v1/sessions` (per bank guide; CyberSource docs also show `/up/v1/capture-contexts`, to be confirmed with bank) |
| Auth | Access key + secret key + profile ID, HMAC-SHA256 | REST HTTP Signature (Merchant ID, Key ID, Shared Secret) |
| Payment UI | Bank hosted page (redirect) | Unified Checkout JS SDK on our checkout page: `Accept(captureContext)` → `unifiedPayments()` → `show()` |
| Result | Browser redirect with form fields (`reason_code`) | Signed JWT result from JS, verified on server, plus webhook (JSON) |
| Format | Form-encoded | JSON |

The bank's 4 steps are: (1) sessions API call, (2) start UC JS on the page, (3) capture the response, (4) webhook (recommended).

## 4. Current `pbb06` code: what changes

Local path on the dev machine: `~/Downloads/pbb/pbb06`

| File | Today | Change |
| --- | --- | --- |
| `controllers/front/payment.php` | Builds SA fields and HMAC signature (`sign`, `signData`, `buildDataToSign`) | Rewrite: sessions API + HTTP Signature + verify capture-context JWT |
| `pbb06.php` → `hookPaymentOptions()` (~L554–656) | Duplicate signing logic, renders form | Use the shared core and render the UC widget |
| `views/templates/hook/pbb06_payment_execution.tpl` | Hidden form POST to SA | Replace with UC JS container + script |
| `controllers/front/validation.php` | Trusts `$_POST['reason_code']` 100/110, **no signature check (security hole)** | Rewrite: verify JWT, match amount/ref, idempotent `validateOrder()` |
| `validation2.php` | Deprecated PS 1.5 duplicate | Delete or redirect |
| `pbb06.php` admin settings (`renderGeneralSettingForm`, `validateGeneralSetting`, `getGeneralSetting`) | `pbb06_ACCESS_KEY`, `_SECRET_KEY`, `_PROFILE_ID`, `_TEST` | Merchant ID, Key ID, Shared Secret, test/live switch, endpoint |
| New: webhook controller | None | `index.php?fc=module&module=pbb06&controller=webhook` |
| `core/core.php` + most of `pbb06.php` | Leftover Skrill template (fake `pbb06.com` URLs, refund/query) | Not touched; flag dead code |

Also: the payment controller currently assigns the secret key to Smarty. Remove that.

Order reference format: `'S' . sprintf("%'.019d", $cart->id)`. Currency: MYR.

## 5. Questions sent to the bank (awaiting answers)

Key ones that block development:
1. Merchant ID per plan? (each has its own SA profile today)
2. REST Key ID + Shared Secret per merchant ID (or a Business Center login)
3. Confirm sessions endpoint and `clientVersion`
4. Sale vs authorise-only; 3-D Secure enabled; Decision Manager?
5. **How the instalment plan is identified:** by merchant ID alone, or by request fields (e.g. `installmentInformation.totalCount`), and in which request
6. Webhook event (`uc.orders.transactionresults`?), callback registration, signature key, IP allow-list
7. Test cards (approved, declined, 3DS frictionless/challenge pass/fail, per instalment plan)
8. Whether the order reference format `S` + 19 digits is still OK
9. SA profiles stay live as fallback until go-live; current receipt URL

Callback URLs given to bank:
- 6m: `https://www.illegear.com/index.php?fc=module&module=pbb06&controller=webhook`
- Straight: `…module=pbb&controller=webhook`
- 12m: `…module=pbb12&controller=webhook`
- 18m: `…module=pbb18&controller=webhook`

## 6. Implementation brief (for Claude in VS Code / developer)

- Shared Unified Checkout core class: HTTP Signature, sessions call, JWT verify (RS256, CyberSource public key by `kid`). No Composer dependency unless agreed.
- Endpoint, autoProcessing vs server-side Payments API, and the instalment mechanism must all be **configurable** until the bank confirms.
- Result endpoint: verify the JWT, check amount/currency/reference against the cart, prevent duplicate orders.
- Webhook: verify signature, update the order idempotently, log every notification (never secrets or card data).
- Keep a **legacy Secure Acceptance toggle** for rollback until go-live.
- Before coding, propose a structure: (A) one module with several payment options, or (B) a shared core plus separate `pbb`/`pbb06`/`pbb12`/`pbb18` modules. Given that the client already has separate modules and callback URLs, **(B) is likely.**

**Sandbox test checklist:** success on Visa and Mastercard for each plan; declined; 3DS frictionless; 3DS challenge pass/fail; customer cancels; browser closed (webhook creates the order); duplicate webhook; order statuses and emails unchanged.

**Acceptance:** instalment payments complete in sandbox and create paid orders; declines/cancels don't; webhook covers a closed browser; bank UAT sign-off; one successful live transaction.

## 7. Webhook message-level encryption (MLE) setup

The UC developer guide says Unified Checkout webhooks are encrypted (MLE), so pbb06 decrypts them before checking the result. Decryption is in `pbb06/classes/Pbb06Jwe.php`. It handles JWE with RSA-OAEP-256 or RSA-OAEP and A128/192/256GCM, and needs no library.

**One-time setup, per environment (sandbox, then production), per module/subscription:**

1. Generate the key pair and certificate (CyberSource Webhooks guide, "Generate"):
   ```
   openssl req -x509 -newkey rsa:2048 -keyout request_private.pem -out request_certificate.pem -days 365 -nodes -subj "/CN=RequestKey/O=Illegear/C=MY"
   ```
2. Register the certificate with CyberSource: `POST /kms/egress/v2/keys-asym` (test host `apitest.cybersource.com`). Put the certificate body on one line, without the BEGIN/END lines, in `keyInformation.pub`. Each webhook subscription needs its own certificate.
3. Create the digital signature key: `POST /kms/egress/v2/keys-sym` (`keyType: sharedSecret`, `provider: nrtd`). Save the returned `keyId` and `key` in the module settings as **Digital signature Key ID** and **Key**. Replace them yearly.
4. Paste the contents of `request_private.pem` into the module settings as **MLE private key (PEM)**. Never commit or email this file.
5. Create the subscription: `POST /notification-subscriptions/v2/webhooks` with `products: [{productId: "unifiedCheckout", eventTypes: ["uc.orders.transactionresults"]}]`, `securityPolicy.securityType: "key"`, and the module's webhook URL as `webhookUrl` and `healthCheckUrl`. On the sandbox (3 Dec 2026) a new subscription had the status `PENDING_REVIEW` and could not be activated through the API: ask CyberSource or PBB to approve it. The sandbox listed this event with `payloadEncryption: false`. The `payments` product was not listed.

**Confirmed by Visa (Jacky Lam):** the body is `{"encryptedRequest": <JWE>}` (RSA-OAEP-256, A256GCM), and the signature covers the decrypted payload.

The webhook log (`ps_pbb06_webhook_log`) marks decrypted notifications with `(mle)` and records decryption failures as `error: MLE ...`.

Inbound webhook IPs (for a firewall allow-list): 198.241.206.21, 198.241.207.21.

## 8. Payment processing, 3-D Secure and double payment protection

**Use Unified Checkout processing ("auto").** On 3 Dec 2026 Visa (Jacky Lam) confirmed that the instalment merchant IDs can use `completeMandate` (CAPTURE, with 3-D Secure), because PBB needs no instalment fields. The webhook is then `uc.orders.transactionresults`. Auto is the default on new installs; stores that already have the module must change the setting. Real instalments can only be checked in live.

Double payment protection in auto mode:

- Browser: if the shop does not answer after a payment, the same result is sent again. No new payment form is opened.
- Server: before each new payment form, Transaction Search is asked whether this cart was already paid. If search does not work, no form is shown. New payments took about 5 seconds to appear in search on the sandbox.
- A customer who pays in two open tabs at the same time can still pay twice.

**The rest of this section is about server processing**, which stays available as a setting.

### Server processing (v2.0.1)

With server processing we call Payer Authentication ourselves, and `uc.orders.transactionresults` is not sent. Keep **3-D Secure** on.

**Payment steps**

1. Unified Checkout returns a transient token to the browser (session without `completeMandate`).
2. `authsetup` controller: `POST /risk/v1/authentication-setups`. The browser then runs the hidden device data iframe (10 seconds at most).
3. `result` controller: `POST /pts/v2/payments` with `actionList: CONSUMER_AUTHENTICATION` and the instalment fields. The answer is paid, refused, or `PENDING_AUTHENTICATION`.
4. If pending: the card bank's OTP window opens. The bank returns to `modules/pbb06/challenge_return.php`. That file does not load PrestaShop on purpose, so the customer's cookie is not replaced. The web server must allow direct access to it.
5. `result` controller: `POST /pts/v2/payments` with `VALIDATE_CONSUMER_AUTHENTICATION`. The 3DS id comes from our database and works once, for the same card and the same amount.

No order is created while 3DS is open or after it failed.

**Double payment protection.** Each payment request is stored in `ps_pbb06_attempt` before it is sent. If the answer is lost, no new payment is sent for that cart until Transaction Search (`/tss/v2/searches`) gives a clear result. If the bank has no record after 15 minutes (`Pbb06ServerPayment::HOLD_SECONDS`), the customer may pay again. If search fails or is unclear, the cart stays blocked: staff must check the payment in Business Center.

**Check on the sandbox**

- The transient token can be used for setup, the 3DS request and the request after the challenge.
- `tokenInformation.transientToken` (the token's `jti`) is accepted by the setup call for a Unified Checkout token.
- The JSON types of the `deviceInformation` fields (the documentation is not consistent: booleans or "Y"/"N").
- The answer for a failed authentication (status, `errorInformation.reason`).
- What happens when 3DS is unavailable for a card: CyberSource may still approve the payment, without liability shift. Ask PBB if this is allowed.
- How long a new payment takes to appear in Transaction Search.
- The content of a `payments.authorization.*` webhook. If it only has the transaction id, the module looks it up.
- The instalment field names (PBB).

## 9. Certificate login (.p12) and message encryption

CyberSource retires the shared secret (HTTP Signature) in March 2027, so the module can log in with a certificate instead.

- In the module settings, upload two .p12 files from Business Center: "REST certificate" and "API Response MLE key". Enter their password once; it is not stored. Once both are saved, they replace the shared secret.
- The private keys are stored in the PrestaShop database. Never put .p12 files, keys or passwords in this repository.
- The settings page shows when each certificate expires. Replace it before that date. The test MLE key expires in June 2027.
- Live keys must be generated in the live Business Center, one set per merchant ID.
- If an encrypted answer cannot be read, the payment counts as "result unknown", never as "not paid".

Found by testing on the real sandbox (the simulated bank did not show these):

- `/risk/v1/authentication-setups` answers 404 to `Accept: application/json`, and `/tss/` answers 406 to `application/hal+json`. The module sends `*/*`.
- Transaction Search does not accept encrypted requests. Its answers can be encrypted.
- Checked: session, 3-D Secure (challenge, frictionless, failed), payment, search and transaction detail. Real card form and OTP page in a browser: checked in both processing modes, including lost answers after a payment. Not checked yet: a real webhook from CyberSource, live instalments.

PBB confirmed that the merchant ID alone selects the instalment plan, so "Send instalment plan to bank" is now "none" for new installs.

## 10. Minimum order amount

PBB (3 Dec 2026): the instalment minimum is RM 500. The setting "Minimum order amount (RM)" defaults to 500.00, also in shops that already have the module; 0 means no minimum.

- The plan is hidden at checkout below the minimum (`hookPaymentOptions`).
- The server checks again before a payment can start (`session`, `authsetup`, `Pbb06ServerPayment::send`).
- Results, webhooks and the recovery of an earlier payment are not checked on purpose: that money has already been taken.
- Legacy Secure Acceptance (rollback) is unchanged.
- **To do:** add the same rule when `pbb12` and `pbb18` are built. `pbb` (straight payment) does not need it.

Also from PBB: the bank splits the full sale into instalments after settlement, sets up Unified Checkout on the four live merchant IDs, and has enabled `/tss/v2` there. The merchant generates the live keys in the CyberSource portal.

## 11. Reference

- Bank guide: "Kick start – Upgrading to Unified Checkout" (PDF, 10 slides). Covers feature comparison, endpoint change, request/response and auth changes, migration steps, payment flow, and FAQ.
- Quotation doc: https://claude.ai/artifact/5vh39yJycGLJZcSbars6tQ
- Scope of Work doc: https://claude.ai/artifact/7g6rK8TRDfqEdmx3y6RAYZ
