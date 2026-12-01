-- Webshop összekötő: per shop state values: cursors (last imported order id, last order history id, customers
-- changed since), last run / last successful run per job.
CREATE TABLE llx_webshopsync_state (
	rowid          integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity         integer DEFAULT 1 NOT NULL,
	shop           integer DEFAULT 1 NOT NULL,
	name           varchar(64) NOT NULL,
	value          varchar(255) NULL,
	tms            timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
