# OB-8A: PayMongo sandbox checkout and reconciliation

Default OFF. Test keys only, one explicitly configured synthetic hotel, same merchant as the existing signed PayMongo sandbox webhook. Do not enable in production or use real guest details.

```env
BOOKING_PAYMONGO_SANDBOX_ENABLED=false
BOOKING_PAYMONGO_TEST_SECRET_KEY=
BOOKING_PAYMONGO_SANDBOX_RETURN_URL=
BOOKING_PAYMONGO_SANDBOX_METHODS=gcash,paymaya,card
PAYMONGO_SANDBOX_WEBHOOK_ENABLED=false
PAYMONGO_SANDBOX_HOTEL_ID=
PAYMONGO_SANDBOX_WEBHOOK_SECRET=
```

Create via POST /api/v1/public/hotels/{slug}/payment-sessions with holdId and checkoutSecret. The server uses the existing online advance snapshot; the client cannot choose amount or redirect URLs. One session per hold, creation ambiguity is recorded and never blindly retried. POST /payment-sessions/{hold}/status returns secret-scoped status and active hosted URL only. Return redirect is not evidence of payment. Existing /api/v1/integrations/paymongo/sandbox/events authenticates events; the checkout payment service retrieves the linked provider session independently. Admins can monitor and reconcile at /api/v1/hotels/{hotel}/online-booking-payments. Scheduler pms:online-payments-reconcile retrieves pending sessions and requests expiry when inventory hold ends. Gateway expiry must be explicitly confirmed. Late test payments are flagged, never revive a hold.

Test-only payments do NOT create a reservation, credit a folio, post a journal, settle a balance, or issue a refund. The existing verified settlement service currently supports cash and bank transfer, not gateway clearing. OB-8B must add a distinct gateway payment/verification method, exact gross/fee/net reconciliation, clearing liability/asset and payout journal controls, live merchant credentials per hotel, verified-payment-to-reservation atomic conversion, refund exceptions and acceptance tests. Do not disguise gateway payments as bank transfers. Provider creation with no known session ID requires manual dashboard investigation, never create a replacement blindly. No production activation until end-to-end sandbox and finance acceptance.

Provider contract: https://docs.paymongo.com/docs/payment-channels-hosted-checkout and https://docs.paymongo.com/reference/checkout-session-resource. The v2 creation and v1 retrieval/expiry contract must be verified against an actual sandbox merchant.
