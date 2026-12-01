# Online booking channel policy (OB-4)

The administrator API stores immutable, per-hotel versions. The public booking channel is **not released**. Activation requested is an expression of intent, not a live switch. Existing staff reservations, finance and rate policy rules are not changed.

Future public quote and booking phases must use the exact saved policy revision and rate-plan policy version and snapshot both on confirmation. They must revalidate all channel restrictions and platform hotel access under the existing inventory lock.

- Lead days use the hotel's local date. Zero means same-day arrival is permitted. Maximum lead days limits arrival, not departure.
- Stay limits intersect the existing engine and applicable rate restrictions.
- Payment modes: pay at hotel (no additional channel advance), online required (positive channel advance minimum), guest choice (online or hotel when the rate permits). A rate requiring prepaid funds cannot be bypassed by choosing pay at hotel.
- Advance is a minimum in addition to existing policy constraints, calculated as the **greater** of the rate-plan deposit and channel minimum (not their sum), capped at eligible room charges; OB-5 must resolve exact tax-inclusive charge basis before quoting. Fixed PHP minor units; percent in basis points; first night and full use the final applicable room charge. Rate-plan mode adds no channel minimum.
- Security deposit is separate from room advance, collected at check-in and handled as a refundable liability, not room revenue.
- Payment hold duration applies only once the inventory hold engine is implemented; never extend an expired hold based only on a late payment.
- Cancellation mode controls the guest's ability to initiate cancellation. Staff-only, request, or self-service within the rate-plan free cancellation window. It does not replace the existing cancellation/no-show fee policy or refund controls.
- Automatic confirmation is permitted only after all prerequisites (including verified payment when required) are satisfied. Manual confirmation requires a later explicit acceptance flow. Staff notification toggle affects future website-booking events only.

Neither this API nor any configured value enables public booking, sends notifications, creates a hold, or posts financial transactions.
