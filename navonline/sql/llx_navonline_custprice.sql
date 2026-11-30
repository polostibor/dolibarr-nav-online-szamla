-- NavOnline: fixed net EUR price of a product for one customer ("Vevői euróárak" tab of the product card). On a EUR
-- proposal / order / invoice of that customer it goes on the line instead of the general "Export ár (EUR)"
CREATE TABLE llx_navonline_custprice (
	rowid          integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity         integer DEFAULT 1 NOT NULL,
	fk_product     integer NOT NULL,
	fk_soc         integer NOT NULL,
	price_eur      double(24,8) NOT NULL,
	note           varchar(255) NULL,
	fk_user        integer NULL,
	datec          datetime NULL,
	tms            timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
