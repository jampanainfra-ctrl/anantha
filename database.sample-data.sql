-- Clearly labeled demonstration records for the admin dashboard and CRM.
-- Import database.sql first, then import this file from phpMyAdmin.
-- These rows are idempotent and do not create real/verified payments or login events.

START TRANSACTION;

INSERT INTO event_bookings
  (booking_reference,client_name,phone,whatsapp_number,email,pin_code,area_from,city_district,client_state,lead_source,event_date,event_type,guests,booking_status,payment_status,proposal_amount,proposal_note,note,created_by)
SELECT 'DEMO-2026-001','DEMO - Arjun Sample','0000000001','0000000001','demo.arjun@example.invalid','530048','Demo Nagar','Visakhapatnam','Andhra Pradesh','Demo data','2026-12-12','Wedding',250,'pending','pending',48000,'DEMO SAMPLE DATA - example proposal','DEMO SAMPLE DATA - safe to delete','admin'
WHERE NOT EXISTS (SELECT 1 FROM event_bookings WHERE booking_reference='DEMO-2026-001');

INSERT INTO event_bookings
  (booking_reference,client_name,phone,whatsapp_number,email,pin_code,area_from,city_district,client_state,lead_source,event_date,event_type,guests,booking_status,payment_status,proposal_amount,proposal_note,note,created_by)
SELECT 'DEMO-2026-002','DEMO - Priya Example','0000000002','0000000002','demo.priya@example.invalid','530048','Demo Nagar','Visakhapatnam','Andhra Pradesh','Demo data','2027-01-09','Engagement',120,'proposal_sent','pending',32000,'DEMO SAMPLE DATA - proposal sent example','DEMO SAMPLE DATA - safe to delete','admin'
WHERE NOT EXISTS (SELECT 1 FROM event_bookings WHERE booking_reference='DEMO-2026-002');

INSERT INTO event_bookings
  (booking_reference,client_name,phone,whatsapp_number,email,pin_code,area_from,city_district,client_state,lead_source,event_date,event_type,guests,booking_status,payment_status,proposal_amount,proposal_note,note,created_by)
SELECT 'DEMO-2026-003','DEMO - Kiran Test','0000000003','0000000003','demo.kiran@example.invalid','530048','Demo Nagar','Visakhapatnam','Andhra Pradesh','Demo data','2027-02-14','Birthday',80,'confirmed','pending',24000,'DEMO SAMPLE DATA - confirmed booking example','DEMO SAMPLE DATA - safe to delete','admin'
WHERE NOT EXISTS (SELECT 1 FROM event_bookings WHERE booking_reference='DEMO-2026-003');

INSERT INTO payments (booking_id,amount,entry_type,payment_mode,transaction_id,paid_on,note,verification_status)
SELECT b.id,5000,'payment','upi','DEMO-PAY-001',CURDATE(),'DEMO SAMPLE DATA - pending verification; not a real payment','pending'
FROM event_bookings b
WHERE b.booking_reference='DEMO-2026-001'
  AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.transaction_id='DEMO-PAY-001');

INSERT INTO payments (booking_id,amount,entry_type,payment_mode,transaction_id,paid_on,note,verification_status)
SELECT b.id,2500,'payment','cash','DEMO-PAY-002',CURDATE(),'DEMO SAMPLE DATA - pending verification; not a real payment','pending'
FROM event_bookings b
WHERE b.booking_reference='DEMO-2026-003'
  AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.transaction_id='DEMO-PAY-002');

INSERT INTO leads (import_key,source_lead_id,created_time,platform,event_type,preferred_event_date,full_name,phone_number,imported_status,lead_status,follow_up_stage,follow_up_due_at)
SELECT SHA2('anantha-demo-lead-001',256),'DEMO-LEAD-001',DATE_FORMAT(NOW(),'%Y-%m-%d %H:%i:%s'),'Demo','Wedding','2027-03-20','DEMO - Lead Interested','0000000011','DEMO SAMPLE DATA','interested','24h',DATE_SUB(NOW(),INTERVAL 1 HOUR)
WHERE NOT EXISTS (SELECT 1 FROM leads WHERE import_key=SHA2('anantha-demo-lead-001',256));

INSERT INTO leads (import_key,source_lead_id,created_time,platform,event_type,preferred_event_date,full_name,phone_number,imported_status,lead_status,follow_up_stage,follow_up_due_at)
SELECT SHA2('anantha-demo-lead-002',256),'DEMO-LEAD-002',DATE_FORMAT(NOW(),'%Y-%m-%d %H:%i:%s'),'Demo','Engagement','2027-04-10','DEMO - Lead New','0000000012','DEMO SAMPLE DATA','new','48h',DATE_ADD(NOW(),INTERVAL 1 DAY)
WHERE NOT EXISTS (SELECT 1 FROM leads WHERE import_key=SHA2('anantha-demo-lead-002',256));

INSERT INTO leads (import_key,source_lead_id,created_time,platform,event_type,preferred_event_date,full_name,phone_number,imported_status,lead_status,follow_up_stage,follow_up_due_at)
SELECT SHA2('anantha-demo-lead-003',256),'DEMO-LEAD-003',DATE_FORMAT(NOW(),'%Y-%m-%d %H:%i:%s'),'Demo','Birthday','2027-05-05','DEMO - Lead Ready','0000000013','DEMO SAMPLE DATA','booking_ready','1week',DATE_ADD(NOW(),INTERVAL 7 DAY)
WHERE NOT EXISTS (SELECT 1 FROM leads WHERE import_key=SHA2('anantha-demo-lead-003',256));

INSERT INTO reviews (booking_id,client_name,event_type,rating,review_text,status,created_by)
SELECT b.id,'DEMO - Sample Reviewer','Wedding',5,'DEMO SAMPLE DATA - example review for admin preview only.','pending','admin'
FROM event_bookings b
WHERE b.booking_reference='DEMO-2026-001'
  AND NOT EXISTS (SELECT 1 FROM reviews r WHERE r.client_name='DEMO - Sample Reviewer' AND r.review_text LIKE 'DEMO SAMPLE DATA%');

COMMIT;

-- To remove these records manually, delete in this order: demo payments, demo reviews,
-- demo leads, demo bookings (by booking_reference), then any dependent records you added.
