-- The type of product Oney asks for on each line of the cart, set by category. A category with no row
-- of its own takes the type of its parent category, then the default type of the module configuration.
--
-- Replayable: the table is created only when it is missing.

CREATE TABLE IF NOT EXISTS `payzen_embedded_category_product_type`
(
    `category_id` INTEGER NOT NULL,
    `product_type` VARCHAR(32) NOT NULL,
    PRIMARY KEY (`category_id`),
    CONSTRAINT `fk_payzen_embedded_category_product_type_category`
        FOREIGN KEY (`category_id`)
        REFERENCES `category` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB;
