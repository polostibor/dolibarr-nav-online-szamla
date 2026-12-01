ALTER TABLE llx_webshopsync_log ADD INDEX idx_webshopsync_log_date (entity, shop, datec);
ALTER TABLE llx_webshopsync_log ADD INDEX idx_webshopsync_log_level (level);
