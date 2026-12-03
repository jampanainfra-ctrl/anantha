# Final application validation

The application was tested on local Apache, PHP 8.2, MariaDB and Chromium with an isolated database seeded from the schema and demo data. Live credentials, customer records and uploads were excluded from the release archive.

| Verification | Passed |
| --- | ---: |
| Pricing, payments and consumed items | 108 |
| Referrals | 57 |
| Required fields and whitespace | 40 |
| Returning-customer booking flow | 28 |
| Bulk package editing | 24 |
| Administrator recovery | 28 |
| Google review handling with fixtures | 28 |
| Clean URL generation | 33 |
| Admin management and access control | 52 |
| Email queue and transports | 52 |
| **Automated functional checks** | **450** |
| Local Apache HTTP checks | 105 |
| Chromium interactions and layout checks | 67 |

The browser checks covered the Terms & Conditions chat, including the source link and the fallback for an unknown policy question. They also covered adding, editing and removing consumed items, invoice totals, signed-in payment links, the first instalment and balance amounts, and WhatsApp referral links. A referred dummy enquiry created one referral use and placed the chosen date on hold. Re-running the reminder job queued no duplicate balance reminder. PHP mail and SMTP both delivered dummy messages to a local test receiver.

Validation fixes included requiring the public enquiry form token, blocking another customer's contact details on a returning-customer booking, keeping unverified payments from confirming a booking, and serving penalty attachments only through the authenticated admin endpoint. Booking date comparisons use the venue's Asia/Kolkata timezone.

Production setup and verification still require the live database credentials, the scheduled email worker and sender, and valid provider credentials for Razorpay, Google Places and MSG91. Razorpay amounts were tested in the application with a simulated response. Live payments, delivery to a real inbox, Google Places requests, OTP delivery and WhatsApp delivery were outside this local run. See [deployment steps](DEPLOYMENT.md).
