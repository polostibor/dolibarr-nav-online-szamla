-- NavOnline: the customer's own item number of a product (per customer, no price), printed on the customer's
-- invoice and delivery note lines ("Vevői cikkszám: ..."); edited on the product card, "Vevői cikkszámok" tab
CREATE TABLE llx_navonline_custref (
	rowid          integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity         integer DEFAULT 1 NOT NULL,
	fk_product     integer NOT NULL,
	fk_soc         integer NOT NULL,
	ref_customer   varchar(128) NOT NULL,
	fk_user        integer NULL,
	datec          datetime NULL,
	tms            timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
