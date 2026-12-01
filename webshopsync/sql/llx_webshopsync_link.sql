-- Webshop összekötő: link between a webshop object and a Dolibarr object (order, customer, document, ...).
-- One row per (shop, object type, remote id): it is the duplicate guard of every import (a repeated run finds the row
-- and does not create the partner, order, invoice or payment again).
CREATE TABLE llx_webshopsync_link (
	rowid          integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity         integer DEFAULT 1 NOT NULL,
	shop           integer DEFAULT 1 NOT NULL,
	objtype        varchar(32) NOT NULL,
	remote_id      varchar(64) NOT NULL,
	remote_ref     varchar(128) NULL,
	element        varchar(32) NULL,
	fk_object      integer NULL,
	status         smallint DEFAULT 0 NOT NULL,
	note           varchar(255) NULL,
	data           text NULL,
	datec          datetime NULL,
	tms            timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
