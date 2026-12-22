-- Fictional/sample seed data. Prices are SAMPLES — owner must set real pricing before launch.
-- Browser voices preview via the visitor's own device (speechSynthesis); they are NOT downloadable
-- and are NOT licensed provider voices. Downloadable voices appear only after the owner adds a
-- provider voice ID (Admin > Voices) with a configured TTS API key.
INSERT INTO plans (slug,name,price_monthly,currency,monthly_chars,max_chars_per_job,can_download,can_custom_voice,sort_order) VALUES
 ('free','Free (sample)',0.00,'INR',5000,1000,0,0,1),
 ('creator','Creator (sample)',999.00,'INR',100000,5000,1,0,2),
 ('pro','Pro (sample)',2499.00,'INR',500000,10000,1,1,3)
ON DUPLICATE KEY UPDATE name=VALUES(name);

INSERT INTO voice_profiles (owner_id,name,locale,language_name,provider,provider_voice_id,gender_label,description,is_custom,is_downloadable,is_active) VALUES
 (NULL,'Device voice — English (India)','en-IN','English (India)','browser',NULL,NULL,'Preview uses a voice installed on the visitor device. Availability varies by browser/OS.',0,0,1),
 (NULL,'Device voice — Hindi (India)','hi-IN','Hindi (India)','browser',NULL,NULL,'Preview uses a Hindi voice on the visitor device if one is installed.',0,0,1),
 (NULL,'Device voice — Marathi (India)','mr-IN','Marathi (India)','browser',NULL,NULL,'Preview uses a Marathi voice on the visitor device if one is installed.',0,0,1),
 (NULL,'Device voice — English (US)','en-US','English (US)','browser',NULL,NULL,'Preview uses a US English voice on the visitor device if one is installed.',0,0,1),
 (NULL,'Device voice — English (UK)','en-GB','English (UK)','browser',NULL,NULL,'Preview uses a UK English voice on the visitor device if one is installed.',0,0,1);

INSERT INTO settings (setting_key,setting_value) VALUES
 ('site_name','VoiceStudio'),('support_email',''),('guest_preview_max_chars','500')
ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value);
