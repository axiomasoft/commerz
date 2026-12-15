<?php

declare(strict_types=1);

use Commerz\Schema\CommerzMigration;
use Packman\Schema\Data\Compiler\ConstraintNames;

return new class extends CommerzMigration
{
    public function up(): void
    {
        $carts = $this->table('carts');
        $placements = $this->table('cart_placements');
        $groups = $this->table('order_groups');
        $orders = $this->table('orders');
        $allocations = $this->table('order_group_allocations');
        $collections = $this->table('payment_collections');
        $legacyUnique = ConstraintNames::unique($orders, 'cart_id');
        $sync = $this->table('checkout_sync_allocation');

        $this->db()->unprepared(<<<SQL
            LOCK TABLE "$orders" IN ACCESS EXCLUSIVE MODE;
            CREATE TABLE "$placements" (
                cart_id uuid PRIMARY KEY REFERENCES "$carts"(id) ON DELETE RESTRICT,
                mode text NOT NULL CHECK (mode IN ('single','group')),
                order_id uuid UNIQUE,
                order_group_id uuid UNIQUE,
                created_at timestamptz(6) NOT NULL,
                UNIQUE (cart_id, mode),
                CHECK ((mode = 'single' AND order_id IS NOT NULL AND order_group_id IS NULL)
                    OR (mode = 'group' AND order_group_id IS NOT NULL AND order_id IS NULL))
            );
            INSERT INTO "$placements" (cart_id, mode, order_id, created_at)
                SELECT cart_id, 'single', id, placed_at FROM "$orders";
            CREATE TABLE "$groups" (
                id uuid PRIMARY KEY,
                cart_id uuid NOT NULL UNIQUE REFERENCES "$carts"(id) ON DELETE RESTRICT,
                placement_mode text GENERATED ALWAYS AS ('group') STORED,
                store_id uuid NOT NULL,
                channel_id uuid NOT NULL,
                customer_ref text,
                currency char(3) NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
                subtotal_minor bigint NOT NULL CHECK (subtotal_minor >= 0),
                discount_total_minor bigint NOT NULL CHECK (discount_total_minor >= 0),
                delivery_total_minor bigint NOT NULL CHECK (delivery_total_minor >= 0),
                tax_total_minor bigint NOT NULL CHECK (tax_total_minor >= 0),
                total_minor bigint NOT NULL CHECK (total_minor >= 0),
                quote_fingerprint char(64) NOT NULL,
                status varchar(32) NOT NULL CHECK (status IN ('placed','partially_completed','completed','cancelled')),
                placed_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                UNIQUE (id, cart_id),
                FOREIGN KEY (cart_id, placement_mode) REFERENCES "$placements"(cart_id, mode) ON DELETE RESTRICT
            );
            ALTER TABLE "$orders"
                DROP CONSTRAINT "$legacyUnique",
                ADD COLUMN order_group_id uuid DEFAULT
                    ((nullif(current_setting('commerz.checkout_child', true), '')::jsonb ->> 'group')::uuid),
                ADD COLUMN seller_ref text DEFAULT
                    (nullif(current_setting('commerz.checkout_child', true), '')::jsonb ->> 'seller'),
                ADD COLUMN placement_mode text GENERATED ALWAYS AS
                    (CASE WHEN order_group_id IS NULL THEN 'single' ELSE 'group' END) STORED,
                ADD CHECK (order_group_id IS NULL OR (seller_ref IS NOT NULL AND btrim(seller_ref) <> '')),
                ADD FOREIGN KEY (cart_id, placement_mode) REFERENCES "$placements"(cart_id, mode) ON DELETE RESTRICT,
                ADD FOREIGN KEY (order_group_id, cart_id) REFERENCES "$groups"(id, cart_id) ON DELETE RESTRICT,
                ADD CONSTRAINT "{$orders}_id_cart_uq" UNIQUE (id, cart_id),
                ADD UNIQUE (order_group_id, seller_ref, id);
            CREATE UNIQUE INDEX "{$orders}_single_cart_uidx" ON "$orders"(cart_id) WHERE order_group_id IS NULL;
            CREATE UNIQUE INDEX "{$orders}_group_seller_uidx" ON "$orders"(order_group_id, seller_ref) WHERE order_group_id IS NOT NULL;
            ALTER TABLE "$placements"
                ADD CONSTRAINT "{$placements}_order_cart_fk" FOREIGN KEY (order_id, cart_id)
                    REFERENCES "$orders"(id, cart_id) ON DELETE RESTRICT DEFERRABLE INITIALLY DEFERRED,
                ADD CONSTRAINT "{$placements}_group_cart_fk" FOREIGN KEY (order_group_id, cart_id)
                    REFERENCES "$groups"(id, cart_id) ON DELETE RESTRICT DEFERRABLE INITIALLY DEFERRED;
            CREATE TABLE "$allocations" (
                id uuid PRIMARY KEY,
                order_group_id uuid NOT NULL REFERENCES "$groups"(id) ON DELETE RESTRICT,
                order_id uuid NOT NULL UNIQUE,
                seller_ref text NOT NULL,
                currency char(3) NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
                subtotal_minor bigint NOT NULL CHECK (subtotal_minor >= 0),
                discount_minor bigint NOT NULL CHECK (discount_minor >= 0),
                delivery_minor bigint NOT NULL CHECK (delivery_minor >= 0),
                tax_minor bigint NOT NULL CHECK (tax_minor >= 0),
                total_minor bigint NOT NULL CHECK (total_minor >= 0),
                status varchar(16) NOT NULL DEFAULT 'placed' CHECK (status IN ('placed','completed','cancelled')),
                captured_minor bigint NOT NULL DEFAULT 0 CHECK (captured_minor >= 0),
                refunded_minor bigint NOT NULL DEFAULT 0 CHECK (refunded_minor BETWEEN 0 AND captured_minor),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                UNIQUE (order_group_id, seller_ref),
                FOREIGN KEY (order_group_id, seller_ref, order_id)
                    REFERENCES "$orders"(order_group_id, seller_ref, id) ON DELETE RESTRICT
            );
            CREATE OR REPLACE FUNCTION "$sync"() RETURNS trigger LANGUAGE plpgsql AS \$fn\$
            BEGIN
                IF TG_TABLE_NAME = '$collections' THEN
                    UPDATE "$allocations" SET captured_minor = captured_minor + (NEW.captured_minor - OLD.captured_minor),
                        updated_at = NEW.updated_at WHERE order_id = NEW.order_id;
                ELSE
                    UPDATE "$allocations" SET captured_minor = captured_minor + (NEW.captured_minor - OLD.captured_minor),
                        refunded_minor = NEW.refunded_minor, status = NEW.state, updated_at = NEW.updated_at WHERE order_id = NEW.id;
                    IF NEW.state <> OLD.state THEN
                        PERFORM 1 FROM "$groups" WHERE id = NEW.order_group_id FOR UPDATE;
                        UPDATE "$groups" SET updated_at = NEW.updated_at, status = (
                            SELECT CASE WHEN bool_and(state = 'cancelled') THEN 'cancelled'
                                WHEN bool_and(state IN ('completed','cancelled')) THEN 'completed'
                                WHEN bool_or(state = 'completed') THEN 'partially_completed' ELSE 'placed' END
                            FROM "$orders" WHERE order_group_id = NEW.order_group_id
                        ) WHERE id = NEW.order_group_id;
                    END IF;
                END IF;
                RETURN NEW;
            END
            \$fn\$;
            CREATE TRIGGER sync_checkout_allocation AFTER UPDATE OF captured_minor, refunded_minor, state ON "$orders"
                FOR EACH ROW WHEN (NEW.order_group_id IS NOT NULL) EXECUTE FUNCTION "$sync"();
            CREATE TRIGGER sync_checkout_allocation AFTER UPDATE OF captured_minor ON "$collections"
                FOR EACH ROW WHEN (NEW.order_id IS NOT NULL AND NEW.captured_minor <> OLD.captured_minor)
                EXECUTE FUNCTION "$sync"();
            SQL);
    }

    public function down(): void
    {
        $groups = $this->table('order_groups');
        $placements = $this->table('cart_placements');
        $orders = $this->table('orders');
        $legacyUnique = ConstraintNames::unique($orders, 'cart_id');

        if ($this->db()->table($groups)->exists()) {
            throw new RuntimeException('Grouped orders cannot be represented by the single-order schema.');
        }

        $this->db()->unprepared(<<<SQL
            DROP TRIGGER sync_checkout_allocation ON "{$this->table('payment_collections')}";
            DROP TRIGGER sync_checkout_allocation ON "$orders";
            DROP FUNCTION IF EXISTS "{$this->table('checkout_sync_allocation')}"();
            DROP TABLE "{$this->table('order_group_allocations')}";
            ALTER TABLE "$placements" DROP CONSTRAINT "{$placements}_order_cart_fk", DROP CONSTRAINT "{$placements}_group_cart_fk";
            DROP INDEX "{$orders}_single_cart_uidx";
            ALTER TABLE "$orders" DROP COLUMN placement_mode, DROP COLUMN order_group_id, DROP COLUMN seller_ref,
                DROP CONSTRAINT "{$orders}_id_cart_uq", ADD CONSTRAINT "$legacyUnique" UNIQUE (cart_id);
            DROP TABLE "$groups";
            DROP TABLE "$placements";
            SQL);
    }
};
