# Handoff: Illegear – Public Bank Secure Acceptance → Unified Checkout migration

_Last updated: 1 Dec 2026_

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
| Bank sandbox credentials | **Waiting on bank** |
| Development | Not started |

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

## 7. Reference

- Bank guide: "Kick start – Upgrading to Unified Checkout" (PDF, 10 slides). Covers feature comparison, endpoint change, request/response and auth changes, migration steps, payment flow, and FAQ.
- Quotation doc: https://claude.ai/artifact/5vh39yJycGLJZcSbars6tQ
- Scope of Work doc: https://claude.ai/artifact/7g6rK8TRDfqEdmx3y6RAYZ
