-- v106: a scheduled WhatsApp report can wait for a set hour (the owner's 10 PM day report)
ALTER TABLE report_schedules ADD COLUMN send_hour TINYINT NULL DEFAULT NULL;
