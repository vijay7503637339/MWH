# Ping4SMS OTP integration

## Send SMS API

The signup API uses the Ping4SMS HTTP API configured in the server-only file:

`api/config/security.php`

Configure the endpoint using the account's API key and DLT-approved template. Keep the key out of GitHub and Flutter.

The configured endpoint must contain these query parameters:

- `key`: Ping4SMS account API key
- `route`: selected route configured for the account
- `sender`: approved sender ID (currently `PNGOTP`)
- `number`: replaced server-side with the candidate's mobile number
- `sms`: replaced server-side with the exact approved message, URL encoded
- `templateid`: approved DLT template ID

The signup SMS body is:

`Dear Customer,{six_digit_otp} is your verification code -PNGOTP`

Ping4SMS documents route IDs as Promotional = 1, Transactional = 2, Optin = 3,
Trans OTP = 4, Promo DND = 5, WhatsApp = 6, and International = 7.
The production endpoint continues to use the route configured in
`MWH_PING4SMS_ENDPOINT`; confirm with Ping4SMS which route is enabled for this
account and approved template before changing it.

## Send API response handling

Ping4SMS documents a numeric unique message ID for an accepted send request.
The signup API now accepts a numeric message ID only when it is not one of the
documented error codes, and stores it in `otp_codes.provider_message_id`.

Documented send error codes:

| Code | Meaning |
| --- | --- |
| 101 | Invalid user / API key |
| 102 | Invalid sender ID |
| 103 | Invalid contact(s) |
| 104 | Invalid route |
| 105 | Invalid message |
| 106 | Spam blocked |
| 107 | Promotional block |
| 108 | Low credits in the selected route |
| 109 | Promotional route sending hours restriction |
| 110 | Invalid DLT template ID |

The signup send endpoint is:

`POST /auth/send_otp.php`

Request JSON:

```json
{ "mobile": "9876543210" }
```

On accepted send, the API returns a random `delivery_ref`. It is an opaque
lookup token; only its SHA-256 hash is stored in the database.

## Delivery Report API

Ping4SMS documents the delivery report endpoint:

`https://site.ping4sms.com/api/dlrapi?key=ACCOUNT_KEY&messageid=UNIQUE_MESSAGE_ID`

It returns a JSON array with `number`, `status`, and `time` fields. Error
codes documented for this endpoint are 101 (invalid user) and 110 (invalid
message ID).

The app-facing endpoint is:

`POST /auth/otp_delivery_report.php`

Request JSON:

```json
{ "delivery_ref": "64-character-reference-returned-by-send-otp" }
```

The backend resolves the reference to the stored provider message ID, calls
Ping4SMS from the server, and returns only the matching mobile's masked number,
delivery status, and time. The Ping4SMS API key and provider message ID are not
returned to the Flutter client.

## Database deployment

For an existing production database, run this migration once before deploying
the updated PHP endpoints:

`database/migrations/017_ping4sms_delivery_reports.sql`

It adds provider message ID, delivery-reference hash, and delivery status/time
columns to `otp_codes`.

## Operational notes

- A successful HTTP status alone does not prove SMS acceptance or delivery.
- A numeric Ping4SMS message ID means the send request was accepted by the
  gateway; the subsequent delivery report is the source for delivery state.
- The report may not be available immediately. The app can check it again later.
- Do not log full API URLs because they contain the account API key.
