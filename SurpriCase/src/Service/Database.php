<?php

namespace App\Service;

use PDO;

final class Database
{
    private PDO $pdo;

    public function __construct()
    {
        $appEnv = $this->setting('APP_ENV') ?: 'dev';
        $host = $this->setting('DATABASE_HOST') ?: ($appEnv === 'prod' ? '' : '127.0.0.1');
        $port = $this->setting('DATABASE_PORT') ?: '3306';
        $name = $this->setting('DATABASE_NAME') ?: ($appEnv === 'prod' ? '' : 'calendrier_avent');
        $user = $this->setting('DATABASE_USER') ?: ($appEnv === 'prod' ? '' : 'root');
        $password = $this->setting('DATABASE_PASSWORD');
        if ($host === '' || $name === '' || $user === '') {
            throw new \RuntimeException('Configurez DATABASE_HOST, DATABASE_NAME et DATABASE_USER dans les variables d’environnement.');
        }
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new \RuntimeException('DATABASE_NAME ne peut contenir que des lettres, chiffres et tirets bas.');
        }

        $createDatabase = $this->booleanSetting('DATABASE_AUTO_CREATE', $appEnv !== 'prod');
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ];
        if ($createDatabase) {
            $server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, $options);
            $server->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        }

        $this->pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $password, $options + [PDO::ATTR_EMULATE_PREPARES => false]);

        if ($this->booleanSetting('DATABASE_AUTO_MIGRATE', $appEnv !== 'prod')) {
            $this->migrate();
        }
    }

    /** Idempotent schema migrations. In production, run only from the deploy command. */
    public function migrate(): void
    {
        $schema = [
            "CREATE TABLE IF NOT EXISTS users (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                first_name VARCHAR(120) NOT NULL,
                last_name VARCHAR(120) NOT NULL,
                email VARCHAR(254) NOT NULL UNIQUE,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS admin_support_requests (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                admin_user_id INT UNSIGNED NOT NULL,
                reason VARCHAR(1000) NOT NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'pending',
                token_hash CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
                requested_at DATETIME NOT NULL,
                decision_at DATETIME NULL,
                consent_expires_at DATETIME NULL,
                started_at DATETIME NULL,
                ended_at DATETIME NULL,
                summary TEXT NULL,
                INDEX idx_admin_support_user (user_id, requested_at),
                INDEX idx_admin_support_admin_status (admin_user_id, status, consent_expires_at),
                CONSTRAINT fk_admin_support_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_admin_support_admin FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS admin_support_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                request_id BIGINT UNSIGNED NOT NULL,
                event_type VARCHAR(16) NOT NULL,
                route_name VARCHAR(160) NOT NULL DEFAULT '',
                page_label VARCHAR(255) NOT NULL DEFAULT '',
                http_method VARCHAR(8) NOT NULL,
                response_status SMALLINT UNSIGNED NOT NULL,
                created_at DATETIME NOT NULL,
                INDEX idx_admin_support_events (request_id, id),
                CONSTRAINT fk_admin_support_event_request FOREIGN KEY (request_id) REFERENCES admin_support_requests(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS lottery_drops (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                scheduled_at DATETIME NOT NULL,
                requires_hold TINYINT(1) NOT NULL DEFAULT 0,
                status ENUM('pending','claimed') NOT NULL DEFAULT 'pending',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                claimed_at DATETIME NULL,
                UNIQUE KEY uniq_lottery_user_hour (user_id, scheduled_at),
                INDEX idx_lottery_drop_pending (user_id, status),
                CONSTRAINT fk_lottery_drop_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS lottery_settings (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                starts_at DATETIME NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS lottery_draws (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                scheduled_at DATETIME NOT NULL,
                drawn_at DATETIME NULL,
                animation_started_at DATETIME NULL,
                animation_ends_at DATETIME NULL,
                winner_user_id INT UNSIGNED NULL,
                winning_segment INT UNSIGNED NULL,
                total_tickets INT UNSIGNED NOT NULL DEFAULT 0,
                participant_count INT UNSIGNED NOT NULL DEFAULT 0,
                CONSTRAINT fk_lottery_draw_winner FOREIGN KEY (winner_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS lottery_draw_entries (
                draw_id TINYINT UNSIGNED NOT NULL,
                segment_index INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL,
                display_name VARCHAR(241) NOT NULL,
                PRIMARY KEY (draw_id, segment_index),
                INDEX idx_lottery_draw_entry_user (draw_id, user_id),
                CONSTRAINT fk_lottery_draw_entry_draw FOREIGN KEY (draw_id) REFERENCES lottery_draws(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS lottery_draw_notifications (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                draw_id TINYINT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL,
                recipient_email VARCHAR(254) NOT NULL,
                first_name VARCHAR(120) NOT NULL DEFAULT '',
                ticket_count INT UNSIGNED NOT NULL,
                is_winner TINYINT(1) NOT NULL DEFAULT 0,
                status ENUM('pending','sending','sent') NOT NULL DEFAULT 'pending',
                locked_at DATETIME NULL,
                next_attempt_at DATETIME NULL,
                sent_at DATETIME NULL,
                last_error VARCHAR(500) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_lottery_draw_user (draw_id, user_id),
                INDEX idx_lottery_draw_notification_status (status, locked_at),
                CONSTRAINT fk_lottery_draw_notification_draw FOREIGN KEY (draw_id) REFERENCES lottery_draws(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS chest_game_settings (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                access_code CHAR(4) CHARACTER SET ascii NOT NULL,
                winner_user_id INT UNSIGNED NULL,
                winner_at DATETIME NULL,
                winner_bonus_entries TINYINT UNSIGNED NOT NULL DEFAULT 0,
                is_closed TINYINT(1) NOT NULL DEFAULT 0,
                CONSTRAINT fk_chest_winner FOREIGN KEY (winner_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS chest_user_attempts (
                user_id INT UNSIGNED NOT NULL PRIMARY KEY,
                attempt_started_at DATETIME NULL,
                attempt_expires_at DATETIME NULL,
                failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                locked_until DATETIME NULL,
                solved_at DATETIME NULL,
                clue_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_chest_attempt_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS lottery_user_schedules (
                user_id INT UNSIGNED NOT NULL PRIMARY KEY,
                visit_token CHAR(32) CHARACTER SET ascii NOT NULL,
                next_drop_at DATETIME NOT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_lottery_schedule_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS lottery_tickets (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                drop_id BIGINT UNSIGNED NOT NULL UNIQUE,
                ticket_code CHAR(32) CHARACTER SET ascii NOT NULL UNIQUE,
                source VARCHAR(24) NOT NULL DEFAULT 'lottery',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_lottery_tickets_user (user_id, created_at),
                CONSTRAINT fk_lottery_ticket_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_lottery_ticket_drop FOREIGN KEY (drop_id) REFERENCES lottery_drops(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS payment_beta_testers (
                user_id INT UNSIGNED NOT NULL PRIMARY KEY,
                added_by_user_id INT UNSIGNED NOT NULL,
                invitation_sent_at DATETIME NULL,
                invitation_token_hash CHAR(64) CHARACTER SET ascii NULL,
                status ENUM('invited','accepted','declined') NOT NULL DEFAULT 'accepted',
                accepted_at DATETIME NULL,
                declined_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_payment_beta_tester_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_payment_beta_tester_admin FOREIGN KEY (added_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS payment_beta_feedback (
                user_id INT UNSIGNED NOT NULL PRIMARY KEY,
                answers_json LONGTEXT NOT NULL,
                submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_payment_beta_feedback_user FOREIGN KEY (user_id) REFERENCES payment_beta_testers(user_id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS payment_beta_reports (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                report LONGTEXT NOT NULL,
                created_at DATETIME NOT NULL,
                emailed_at DATETIME NULL,
                error_message VARCHAR(500) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS calendars (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                token CHAR(48) CHARACTER SET ascii NOT NULL UNIQUE,
                recipient_first_name VARCHAR(120) NOT NULL DEFAULT '',
                recipient_last_name VARCHAR(120) NOT NULL DEFAULT '',
                recipient_email VARCHAR(254) NOT NULL DEFAULT '',
                daily_reminder TINYINT(1) NOT NULL DEFAULT 0,
                include_day25 TINYINT(1) NOT NULL DEFAULT 0,
                allow_recipient_promo TINYINT(1) NOT NULL DEFAULT 0,
                plan ENUM('leger','standard','pro') NOT NULL DEFAULT 'leger',
                INDEX idx_calendars_user (user_id),
                CONSTRAINT fk_calendars_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS calendar_recipients (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                calendar_id INT UNSIGNED NOT NULL,
                order_item_id BIGINT UNSIGNED NULL,
                first_name VARCHAR(120) NOT NULL,
                last_name VARCHAR(120) NOT NULL,
                email VARCHAR(254) NOT NULL,
                token CHAR(48) CHARACTER SET ascii NOT NULL UNIQUE,
                is_primary TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_calendar_recipient_calendar (calendar_id),
                INDEX idx_calendar_recipient_order_item (order_item_id),
                CONSTRAINT fk_calendar_recipient_calendar FOREIGN KEY (calendar_id) REFERENCES calendars(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS scheduled_calendar_invitations (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                calendar_id INT UNSIGNED NOT NULL,
                recipient_id INT UNSIGNED NOT NULL,
                recipient_email VARCHAR(254) NOT NULL,
                recipient_first_name VARCHAR(120) NOT NULL,
                owner_name VARCHAR(241) NOT NULL,
                calendar_url VARCHAR(1000) NOT NULL,
                personal_message TEXT NOT NULL,
                scheduled_at DATETIME NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'queued',
                error_message VARCHAR(500) NULL,
                sent_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_scheduled_invitation_status_time (status, scheduled_at),
                INDEX idx_scheduled_invitation_recipient (recipient_id, status),
                CONSTRAINT fk_scheduled_invitation_calendar FOREIGN KEY (calendar_id) REFERENCES calendars(id) ON DELETE CASCADE,
                CONSTRAINT fk_scheduled_invitation_recipient FOREIGN KEY (recipient_id) REFERENCES calendar_recipients(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS days (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                calendar_id INT UNSIGNED NOT NULL,
                day_number TINYINT UNSIGNED NOT NULL,
                message TEXT NOT NULL,
                image_path VARCHAR(255) NOT NULL DEFAULT '',
                is_special TINYINT(1) NOT NULL DEFAULT 0,
                UNIQUE KEY uniq_calendar_day (calendar_id, day_number),
                CONSTRAINT fk_days_calendar FOREIGN KEY (calendar_id) REFERENCES calendars(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS day_images (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                day_id INT UNSIGNED NOT NULL,
                image_path VARCHAR(255) NOT NULL,
                sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_day_images_day_order (day_id, sort_order, id),
                CONSTRAINT fk_day_images_day FOREIGN KEY (day_id) REFERENCES days(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS ai_credit_accounts (
                user_id INT UNSIGNED NOT NULL PRIMARY KEY,
                balance_cents BIGINT NOT NULL DEFAULT 0,
                initial_grant_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_ai_credits_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS ai_credit_transactions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                amount_cents BIGINT NOT NULL,
                event_type VARCHAR(32) NOT NULL,
                feature VARCHAR(40) NOT NULL,
                calendar_id INT UNSIGNED NULL,
                model VARCHAR(100) NULL,
                provider_request_id VARCHAR(190) NULL,
                input_tokens INT UNSIGNED NULL,
                output_tokens INT UNSIGNED NULL,
                estimated_cost_usd_micros BIGINT UNSIGNED NULL,
                details JSON NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_ai_credit_user_created (user_id, created_at),
                UNIQUE KEY uniq_ai_provider_request (provider_request_id),
                UNIQUE KEY uniq_ai_calendar_grant (user_id, calendar_id, event_type, feature),
                CONSTRAINT fk_ai_transaction_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_ai_transaction_calendar FOREIGN KEY (calendar_id) REFERENCES calendars(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS ai_credit_purchases (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                provider VARCHAR(40) NOT NULL,
                provider_checkout_id VARCHAR(190) NULL,
                provider_payment_id VARCHAR(190) NULL,
                idempotency_key CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
                status VARCHAR(32) NOT NULL DEFAULT 'creating',
                credit_cents INT UNSIGNED NOT NULL,
                commission_cents INT UNSIGNED NOT NULL,
                amount_cents INT UNSIGNED NOT NULL,
                currency CHAR(3) NOT NULL DEFAULT 'EUR',
                failure_code VARCHAR(100) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                paid_at DATETIME NULL,
                INDEX idx_ai_credit_purchase_user (user_id, created_at),
                UNIQUE KEY uniq_ai_credit_checkout (provider, provider_checkout_id),
                CONSTRAINT fk_ai_credit_purchase_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS opened_days (
                calendar_id INT UNSIGNED NOT NULL,
                day_number TINYINT UNSIGNED NOT NULL,
                opened_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (calendar_id, day_number),
                CONSTRAINT fk_opened_days_calendar FOREIGN KEY (calendar_id) REFERENCES calendars(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS login_codes (
                email VARCHAR(254) NOT NULL PRIMARY KEY,
                code_hash VARCHAR(255) NOT NULL,
                expires_at BIGINT NOT NULL,
                failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                first_name VARCHAR(120) NOT NULL DEFAULT '',
                last_name VARCHAR(120) NOT NULL DEFAULT ''
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS remember_tokens (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                token_hash CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
                expires_at BIGINT UNSIGNED NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_remember_tokens_user_expiry (user_id, expires_at),
                CONSTRAINT fk_remember_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS received_calendars (
                recipient_id INT UNSIGNED NOT NULL PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                personal_message TEXT NOT NULL,
                status ENUM('pending','accepted') NOT NULL DEFAULT 'pending',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                accepted_at DATETIME NULL,
                INDEX idx_received_calendars_user_status (user_id, status, created_at),
                CONSTRAINT fk_received_calendars_recipient FOREIGN KEY (recipient_id) REFERENCES calendar_recipients(id) ON DELETE CASCADE,
                CONSTRAINT fk_received_calendars_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS login_code_rate_limits (
                bucket_hash CHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
                window_started_at BIGINT UNSIGNED NOT NULL,
                attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                INDEX idx_login_code_rate_window (window_started_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS newsletter_subscribers (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(254) NOT NULL UNIQUE,
                unsubscribe_token CHAR(48) CHARACTER SET ascii NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                user_id INT UNSIGNED NULL,
                consent_source VARCHAR(32) NOT NULL DEFAULT 'legacy',
                subscribed_at DATETIME NULL,
                unsubscribed_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_newsletter_user (user_id),
                UNIQUE KEY uniq_newsletter_unsubscribe_token (unsubscribe_token),
                CONSTRAINT fk_newsletter_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS newsletter_campaigns (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                subject VARCHAR(200) NOT NULL,
                body TEXT NOT NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'draft',
                recipient_count INT UNSIGNED NOT NULL DEFAULT 0,
                sent_count INT UNSIGNED NOT NULL DEFAULT 0,
                failed_count INT UNSIGNED NOT NULL DEFAULT 0,
                created_by INT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                sent_at DATETIME NULL,
                INDEX idx_newsletter_campaign_created (created_at),
                CONSTRAINT fk_newsletter_campaign_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS newsletter_campaign_deliveries (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                campaign_id BIGINT UNSIGNED NOT NULL,
                recipient_email VARCHAR(254) NOT NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'queued',
                error_message VARCHAR(500) NULL,
                sent_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_campaign_recipient (campaign_id, recipient_email),
                INDEX idx_campaign_delivery_status (campaign_id, status),
                CONSTRAINT fk_campaign_delivery_campaign FOREIGN KEY (campaign_id) REFERENCES newsletter_campaigns(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS seller_profiles (
                id TINYINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                legal_name VARCHAR(190) NOT NULL DEFAULT '',
                trade_name VARCHAR(190) NULL,
                legal_form VARCHAR(100) NULL,
                siren CHAR(9) NULL,
                siret CHAR(14) NULL,
                vat_number VARCHAR(32) NULL,
                vat_regime VARCHAR(40) NOT NULL DEFAULT 'unconfigured',
                vat_exemption_mention VARCHAR(255) NULL,
                address_line1 VARCHAR(255) NULL,
                address_line2 VARCHAR(255) NULL,
                postal_code VARCHAR(32) NULL,
                city VARCHAR(120) NULL,
                region VARCHAR(120) NULL,
                country_code CHAR(2) NOT NULL DEFAULT 'FR',
                contact_email VARCHAR(254) NULL,
                invoice_prefix VARCHAR(20) NOT NULL DEFAULT 'FA',
                next_invoice_number BIGINT UNSIGNED NOT NULL DEFAULT 1,
                payment_terms_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS orders (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                order_reference CHAR(24) CHARACTER SET ascii NOT NULL UNIQUE,
                user_id INT UNSIGNED NOT NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'demo_fulfilled',
                payment_status VARCHAR(32) NOT NULL DEFAULT 'not_started',
                currency CHAR(3) NOT NULL DEFAULT 'EUR',
                subtotal_cents BIGINT UNSIGNED NULL,
                tax_cents BIGINT UNSIGNED NULL,
                total_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
                tax_calculation_status VARCHAR(32) NOT NULL DEFAULT 'unconfigured',
                buyer_type VARCHAR(20) NOT NULL DEFAULT 'individual',
                buyer_first_name VARCHAR(120) NOT NULL,
                buyer_last_name VARCHAR(120) NOT NULL,
                buyer_email VARCHAR(254) NOT NULL,
                buyer_phone VARCHAR(40) NULL,
                buyer_company_name VARCHAR(190) NULL,
                buyer_siren CHAR(9) NULL,
                buyer_vat_number VARCHAR(32) NULL,
                buyer_address_line1 VARCHAR(255) NULL,
                buyer_address_line2 VARCHAR(255) NULL,
                buyer_postal_code VARCHAR(32) NULL,
                buyer_city VARCHAR(120) NULL,
                buyer_region VARCHAR(120) NULL,
                buyer_country_code CHAR(2) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_orders_user_created (user_id, created_at),
                CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS order_items (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                order_id BIGINT UNSIGNED NOT NULL,
                item_type VARCHAR(32) NOT NULL DEFAULT 'calendar',
                product_code VARCHAR(40) NOT NULL,
                description VARCHAR(255) NOT NULL,
                quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                currency CHAR(3) NOT NULL DEFAULT 'EUR',
                unit_price_cents BIGINT UNSIGNED NOT NULL,
                subtotal_cents BIGINT UNSIGNED NULL,
                total_cents BIGINT UNSIGNED NOT NULL,
                tax_rate_basis_points SMALLINT UNSIGNED NULL,
                tax_cents BIGINT UNSIGNED NULL,
                promo_eligible TINYINT(1) NOT NULL DEFAULT 0,
                recipient_first_name VARCHAR(120) NOT NULL DEFAULT '',
                recipient_last_name VARCHAR(120) NOT NULL DEFAULT '',
                recipient_email VARCHAR(254) NOT NULL DEFAULT '',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_order_items_order (order_id),
                CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS payments (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                order_id BIGINT UNSIGNED NOT NULL,
                provider VARCHAR(40) NOT NULL,
                provider_payment_id VARCHAR(190) NULL,
                provider_checkout_id VARCHAR(190) NULL,
                provider_customer_id VARCHAR(190) NULL,
                idempotency_key CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
                status VARCHAR(32) NOT NULL DEFAULT 'created',
                amount_cents BIGINT UNSIGNED NOT NULL,
                promotion_code VARCHAR(100) NULL,
                promo_code_id INT UNSIGNED NULL,
                promo_code_redemption_id BIGINT UNSIGNED NULL,
                discount_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
                currency CHAR(3) NOT NULL DEFAULT 'EUR',
                payment_method_type VARCHAR(40) NULL,
                failure_code VARCHAR(100) NULL,
                failure_message VARCHAR(500) NULL,
                refunded_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                paid_at DATETIME NULL,
                INDEX idx_payments_order (order_id),
                UNIQUE KEY uniq_payment_provider_id (provider, provider_payment_id),
                CONSTRAINT fk_payments_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS payment_order_allocations (
                payment_id BIGINT UNSIGNED NOT NULL,
                order_id BIGINT UNSIGNED NOT NULL,
                amount_cents BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (payment_id, order_id),
                INDEX idx_payment_allocations_order (order_id),
                CONSTRAINT fk_payment_allocations_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE CASCADE,
                CONSTRAINT fk_payment_allocations_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS refund_requests (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                payment_id BIGINT UNSIGNED NOT NULL,
                order_id BIGINT UNSIGNED NOT NULL,
                requested_by_user_id INT UNSIGNED NOT NULL,
                amount_cents BIGINT UNSIGNED NOT NULL,
                requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                scheduled_for DATE NOT NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'pending',
                approved_at DATETIME NULL,
                initiated_at DATETIME NULL,
                notification_sent_at DATETIME NULL,
                created_by_user_id INT UNSIGNED NOT NULL,
                INDEX idx_refund_requests_status_date (status, scheduled_for),
                INDEX idx_refund_requests_payment (payment_id, status),
                CONSTRAINT fk_refund_requests_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE RESTRICT,
                CONSTRAINT fk_refund_requests_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
                CONSTRAINT fk_refund_requests_user FOREIGN KEY (requested_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_refund_requests_admin FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS payment_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                payment_id BIGINT UNSIGNED NULL,
                provider VARCHAR(40) NOT NULL,
                provider_event_id VARCHAR(190) NOT NULL,
                event_type VARCHAR(120) NOT NULL,
                processing_status VARCHAR(32) NOT NULL DEFAULT 'received',
                error_message VARCHAR(500) NULL,
                received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                processed_at DATETIME NULL,
                UNIQUE KEY uniq_provider_event (provider, provider_event_id),
                INDEX idx_payment_events_payment (payment_id),
                CONSTRAINT fk_payment_events_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS promo_codes (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(60) NOT NULL UNIQUE,
                discount_percent TINYINT UNSIGNED NOT NULL,
                applies_to ENUM('cheapest_calendar','order_total','cheapest_product') NOT NULL,
                single_use TINYINT(1) NOT NULL DEFAULT 0,
                per_account TINYINT(1) NOT NULL DEFAULT 0,
                beta_only TINYINT(1) NOT NULL DEFAULT 0,
                first_order_only TINYINT(1) NOT NULL DEFAULT 0,
                valid_from DATE NULL,
                expires_at DATE NULL,
                source_recipient_id INT UNSIGNED NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_by_user_id INT UNSIGNED NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_promo_codes_active (is_active),
                UNIQUE KEY uniq_promo_code_recipient_source (source_recipient_id),
                CONSTRAINT fk_promo_code_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS promo_code_redemptions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                promo_code_id INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL,
                order_id BIGINT UNSIGNED NOT NULL,
                payment_id BIGINT UNSIGNED NULL,
                discount_cents BIGINT UNSIGNED NOT NULL,
                status ENUM('reserved','redeemed','released') NOT NULL DEFAULT 'reserved',
                single_use_lock TINYINT UNSIGNED NULL,
                per_user_lock TINYINT UNSIGNED NULL,
                reserved_until DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                redeemed_at DATETIME NULL,
                UNIQUE KEY uniq_promo_code_single_use_lock (promo_code_id, single_use_lock),
                UNIQUE KEY uniq_promo_code_per_user_lock (promo_code_id, user_id, per_user_lock),
                UNIQUE KEY uniq_promo_redemption_payment (payment_id),
                INDEX idx_promo_redemptions_order (order_id, status),
                INDEX idx_promo_redemptions_user (user_id, status),
                CONSTRAINT fk_promo_redemption_code FOREIGN KEY (promo_code_id) REFERENCES promo_codes(id) ON DELETE RESTRICT,
                CONSTRAINT fk_promo_redemption_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_promo_redemption_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
                CONSTRAINT fk_promo_redemption_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS payment_notifications (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                payment_id BIGINT UNSIGNED NOT NULL,
                outcome VARCHAR(20) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                error_message VARCHAR(500) NULL,
                sent_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_payment_notification (payment_id, outcome),
                INDEX idx_payment_notification_status (status),
                CONSTRAINT fk_payment_notification_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS invoices (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                order_id BIGINT UNSIGNED NOT NULL,
                original_invoice_id BIGINT UNSIGNED NULL,
                document_type VARCHAR(20) NOT NULL DEFAULT 'invoice',
                status VARCHAR(20) NOT NULL DEFAULT 'draft',
                invoice_number VARCHAR(40) NULL UNIQUE,
                currency CHAR(3) NOT NULL DEFAULT 'EUR',
                subtotal_cents BIGINT UNSIGNED NULL,
                tax_cents BIGINT UNSIGNED NULL,
                total_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
                transaction_category VARCHAR(20) NULL,
                seller_legal_name VARCHAR(190) NOT NULL DEFAULT '',
                seller_trade_name VARCHAR(190) NULL,
                seller_legal_form VARCHAR(100) NULL,
                seller_siren CHAR(9) NULL,
                seller_siret CHAR(14) NULL,
                seller_vat_number VARCHAR(32) NULL,
                seller_vat_regime VARCHAR(40) NULL,
                seller_vat_mention VARCHAR(255) NULL,
                seller_address_line1 VARCHAR(255) NULL,
                seller_address_line2 VARCHAR(255) NULL,
                seller_postal_code VARCHAR(32) NULL,
                seller_city VARCHAR(120) NULL,
                seller_region VARCHAR(120) NULL,
                seller_country_code CHAR(2) NULL,
                seller_email VARCHAR(254) NULL,
                buyer_type VARCHAR(20) NOT NULL DEFAULT 'individual',
                buyer_first_name VARCHAR(120) NOT NULL,
                buyer_last_name VARCHAR(120) NOT NULL,
                buyer_email VARCHAR(254) NOT NULL,
                buyer_phone VARCHAR(40) NULL,
                buyer_company_name VARCHAR(190) NULL,
                buyer_siren CHAR(9) NULL,
                buyer_vat_number VARCHAR(32) NULL,
                buyer_address_line1 VARCHAR(255) NULL,
                buyer_address_line2 VARCHAR(255) NULL,
                buyer_postal_code VARCHAR(32) NULL,
                buyer_city VARCHAR(120) NULL,
                buyer_region VARCHAR(120) NULL,
                buyer_country_code CHAR(2) NULL,
                payment_terms_days SMALLINT UNSIGNED NULL,
                issued_at DATETIME NULL,
                due_date DATE NULL,
                paid_at DATETIME NULL,
                pdf_storage_key VARCHAR(500) NULL,
                pdf_sha256 CHAR(64) NULL,
                electronic_status VARCHAR(32) NOT NULL DEFAULT 'not_applicable_yet',
                electronic_platform VARCHAR(100) NULL,
                electronic_reference VARCHAR(190) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_invoices_order (order_id),
                CONSTRAINT fk_invoices_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
                CONSTRAINT fk_invoices_original FOREIGN KEY (original_invoice_id) REFERENCES invoices(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS invoice_lines (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                invoice_id BIGINT UNSIGNED NOT NULL,
                product_code VARCHAR(40) NULL,
                description VARCHAR(255) NOT NULL,
                quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                unit_price_cents BIGINT UNSIGNED NOT NULL,
                total_cents BIGINT UNSIGNED NOT NULL,
                tax_rate_basis_points SMALLINT UNSIGNED NULL,
                tax_cents BIGINT UNSIGNED NULL,
                INDEX idx_invoice_lines_invoice (invoice_id),
                CONSTRAINT fk_invoice_lines_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS invoice_deliveries (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                invoice_id BIGINT UNSIGNED NOT NULL,
                recipient_email VARCHAR(254) NOT NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'queued',
                provider_message_id VARCHAR(190) NULL,
                error_message VARCHAR(500) NULL,
                attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                sent_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_invoice_deliveries_invoice (invoice_id),
                CONSTRAINT fk_invoice_deliveries_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(100) NOT NULL PRIMARY KEY,
                applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];

        foreach ($schema as $statement) {
            $this->pdo->exec($statement);
        }

        $startDate = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'));
        if ($startDate->format('H:i:s') >= '22:25:00') $startDate = $startDate->modify('+1 day');
        $startAt = $startDate->setTime(22, 25)->format('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT IGNORE INTO lottery_settings (id, starts_at) VALUES (1, ?)')->execute([$startAt]);
        $drawAtSetting = $this->setting('LOTTERY_DRAW_AT') ?: '2026-12-25 23:00:00';
        $drawAt = (new \DateTimeImmutable($drawAtSetting, new \DateTimeZone('Europe/Paris')))
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT IGNORE INTO lottery_draws (id, scheduled_at) VALUES (1, ?)')->execute([$drawAt]);
        $this->ensureColumn('lottery_draws', 'animation_started_at', 'DATETIME NULL');
        $this->ensureColumn('lottery_draws', 'animation_ends_at', 'DATETIME NULL');
        $this->ensureColumn('lottery_draws', 'winning_segment', 'INT UNSIGNED NULL');
        $scheduleMigration = $this->pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)');
        $scheduleMigration->execute(['2026_12_lottery_draw_schedule']);
        if ($scheduleMigration->rowCount() === 1) {
            $this->pdo->prepare('UPDATE lottery_draws SET scheduled_at = ? WHERE id = 1 AND drawn_at IS NULL')->execute([$drawAt]);
        }

        $this->ensureColumn('lottery_settings', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
        $this->pdo->exec('UPDATE lottery_settings SET is_active = 0 WHERE id = 1');
        $this->pdo->prepare('INSERT IGNORE INTO chest_game_settings (id, access_code) VALUES (1, ?)')
            ->execute([sprintf('%04d', random_int(0, 9999))]);

        $this->ensureColumn('payments', 'promotion_code', 'VARCHAR(100) NULL');
        $this->ensureColumn('lottery_drops', 'requires_hold', 'TINYINT(1) NOT NULL DEFAULT 0');
        $this->ensureColumn('lottery_tickets', 'source', "VARCHAR(24) NOT NULL DEFAULT 'lottery'");
        $this->ensureColumn('chest_user_attempts', 'clue_count', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0');
        $this->ensureColumn('chest_game_settings', 'is_closed', 'TINYINT(1) NOT NULL DEFAULT 0');
        $this->ensureColumn('lottery_draw_notifications', 'next_attempt_at', 'DATETIME NULL');
        $this->pdo->exec("UPDATE lottery_tickets lt JOIN users u ON u.id = lt.user_id SET lt.source = 'owner_excluded' WHERE LOWER(u.email) IN ('mthuet.pro@gmail.com', 'mattmatt.thuet@gmail.com') AND lt.source IN ('lottery','chest_bonus')");
        $this->ensureColumn('payments', 'promo_code_id', 'INT UNSIGNED NULL');
        $this->ensureColumn('payments', 'promo_code_redemption_id', 'BIGINT UNSIGNED NULL');
        $this->ensureColumn('payments', 'discount_cents', 'BIGINT UNSIGNED NOT NULL DEFAULT 0');
        $this->ensureColumn('promo_codes', 'per_account', 'TINYINT(1) NOT NULL DEFAULT 0');
        $this->ensureColumn('promo_code_redemptions', 'per_user_lock', 'TINYINT UNSIGNED NULL');
        $this->ensureIndex('promo_code_redemptions', 'uniq_promo_code_per_user_lock', 'UNIQUE KEY uniq_promo_code_per_user_lock (promo_code_id, user_id, per_user_lock)');

        $this->ensureColumn('payment_beta_testers', 'invitation_token_hash', 'CHAR(64) CHARACTER SET ascii NULL');
        $this->ensureColumn('payment_beta_testers', 'status', "ENUM('invited','accepted','declined') NOT NULL DEFAULT 'accepted'");
        $this->ensureColumn('payment_beta_testers', 'accepted_at', 'DATETIME NULL');
        $this->ensureColumn('payment_beta_testers', 'declined_at', 'DATETIME NULL');

        $this->ensureColumn('calendar_recipients', 'order_item_id', 'BIGINT UNSIGNED NULL');
        $this->pdo->exec('UPDATE calendar_recipients cr JOIN calendars c ON c.id = cr.calendar_id SET cr.order_item_id = c.order_item_id WHERE cr.order_item_id IS NULL');
        $this->pdo->exec('INSERT IGNORE INTO calendar_recipients (calendar_id, order_item_id, first_name, last_name, email, token, is_primary) SELECT id, order_item_id, recipient_first_name, recipient_last_name, recipient_email, token, 1 FROM calendars');

        $this->pdo->exec("INSERT IGNORE INTO seller_profiles (id, legal_name) VALUES (1, '')");

        $userColumns = [
            'billing_type' => "ENUM('individual','business') NOT NULL DEFAULT 'individual'",
            'billing_company_name' => 'VARCHAR(190) NULL',
            'billing_siren' => 'CHAR(9) NULL',
            'billing_vat_number' => 'VARCHAR(32) NULL',
            'billing_address_line1' => 'VARCHAR(255) NULL',
            'billing_address_line2' => 'VARCHAR(255) NULL',
            'billing_postal_code' => 'VARCHAR(32) NULL',
            'billing_city' => 'VARCHAR(120) NULL',
            'billing_region' => 'VARCHAR(120) NULL',
            'billing_country_code' => 'CHAR(2) NULL',
            'billing_phone' => 'VARCHAR(40) NULL',
        ];
        foreach ($userColumns as $column => $definition) {
            $this->ensureColumn('users', $column, $definition);
        }

        $this->ensureColumn('login_codes', 'newsletter_opt_in', 'TINYINT(1) NOT NULL DEFAULT 0');
        $this->ensureColumn('login_codes', 'failed_attempts', 'TINYINT UNSIGNED NOT NULL DEFAULT 0');
        $this->ensureColumn('newsletter_subscribers', 'unsubscribe_token', 'CHAR(48) CHARACTER SET ascii NULL');
        $this->ensureColumn('newsletter_subscribers', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
        $this->ensureColumn('newsletter_subscribers', 'user_id', 'INT UNSIGNED NULL');
        $this->ensureColumn('newsletter_subscribers', 'consent_source', "VARCHAR(32) NOT NULL DEFAULT 'legacy'");
        $this->ensureColumn('newsletter_subscribers', 'subscribed_at', 'DATETIME NULL');
        $this->ensureColumn('newsletter_subscribers', 'unsubscribed_at', 'DATETIME NULL');
        $this->ensureColumn('newsletter_campaigns', 'created_by', 'INT UNSIGNED NULL');
        $hasUnsubscribeIndex = $this->pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'newsletter_subscribers' AND INDEX_NAME = 'uniq_newsletter_unsubscribe_token'")->fetchColumn();
        if (!(int) $hasUnsubscribeIndex) {
            $this->pdo->exec('ALTER TABLE newsletter_subscribers ADD UNIQUE INDEX uniq_newsletter_unsubscribe_token (unsubscribe_token)');
        }
        $missingTokens = $this->pdo->query('SELECT id FROM newsletter_subscribers WHERE unsubscribe_token IS NULL')->fetchAll(PDO::FETCH_COLUMN);
        $setToken = $this->pdo->prepare('UPDATE newsletter_subscribers SET unsubscribe_token = ?, subscribed_at = COALESCE(subscribed_at, created_at) WHERE id = ?');
        foreach ($missingTokens as $subscriberId) {
            $setToken->execute([bin2hex(random_bytes(24)), $subscriberId]);
        }
        $this->pdo->exec('UPDATE newsletter_subscribers ns JOIN users u ON u.email = ns.email SET ns.user_id = u.id WHERE ns.user_id IS NULL');

        // Make the calendar-to-order-item relationship nullable for existing demo calendars.
        $this->ensureColumn('calendars', 'order_item_id', 'BIGINT UNSIGNED NULL');
        $this->ensureColumn('calendars', 'include_day25', 'TINYINT(1) NOT NULL DEFAULT 0');
        $this->ensureColumn('days', 'is_special', 'TINYINT(1) NOT NULL DEFAULT 0');
        $this->ensureColumn('calendars', 'allow_recipient_promo', 'TINYINT(1) NOT NULL DEFAULT 0');
        $this->ensureColumn('promo_codes', 'first_order_only', 'TINYINT(1) NOT NULL DEFAULT 0');
        $this->ensureColumn('promo_codes', 'valid_from', 'DATE NULL');
        $this->ensureColumn('promo_codes', 'expires_at', 'DATE NULL');
        $this->ensureColumn('promo_codes', 'source_recipient_id', 'INT UNSIGNED NULL');
        $this->ensureColumn('order_items', 'promo_eligible', 'TINYINT(1) NOT NULL DEFAULT 0');
        $this->ensureIndex('promo_codes', 'uniq_promo_code_recipient_source', 'UNIQUE KEY uniq_promo_code_recipient_source (source_recipient_id)');
        $promoScopeType = (string) $this->pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_codes' AND COLUMN_NAME = 'applies_to'")->fetchColumn();
        if (!str_contains($promoScopeType, 'cheapest_product')) {
            $this->pdo->exec("ALTER TABLE promo_codes MODIFY applies_to ENUM('cheapest_calendar','order_total','cheapest_product') NOT NULL");
        }
        $hasPromoRecipientForeignKey = $this->pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_codes' AND CONSTRAINT_NAME = 'fk_promo_code_recipient_source'")->fetchColumn();
        if (!(int) $hasPromoRecipientForeignKey) {
            $this->pdo->exec('ALTER TABLE promo_codes ADD CONSTRAINT fk_promo_code_recipient_source FOREIGN KEY (source_recipient_id) REFERENCES calendar_recipients(id) ON DELETE SET NULL');
        }
        $hasOrderItemIndex = $this->pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'calendars' AND INDEX_NAME = 'idx_calendars_order_item'")->fetchColumn();
        if (!(int) $hasOrderItemIndex) {
            $this->pdo->exec('ALTER TABLE calendars ADD UNIQUE INDEX idx_calendars_order_item (order_item_id)');
        }
        $hasOrderItemForeignKey = $this->pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'calendars' AND CONSTRAINT_NAME = 'fk_calendars_order_item'")->fetchColumn();
        if (!(int) $hasOrderItemForeignKey) {
            $this->pdo->exec('ALTER TABLE calendars ADD CONSTRAINT fk_calendars_order_item FOREIGN KEY (order_item_id) REFERENCES order_items(id) ON DELETE SET NULL');
        }

        // Upgrade the original single-calendar schema without discarding user data.
        $hasUserIndex = $this->pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'calendars' AND INDEX_NAME = 'idx_calendars_user'")->fetchColumn();
        if (!(int) $hasUserIndex) {
            $this->pdo->exec('ALTER TABLE calendars ADD INDEX idx_calendars_user (user_id)');
        }
        $uniqueUserIndexes = $this->pdo->query("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'calendars' AND NON_UNIQUE = 0 AND COLUMN_NAME = 'user_id' AND INDEX_NAME <> 'PRIMARY'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($uniqueUserIndexes as $indexName) {
            $this->pdo->exec('ALTER TABLE calendars DROP INDEX `'.str_replace('`', '``', $indexName).'`');
        }

        $this->pdo->exec("INSERT IGNORE INTO days (calendar_id, day_number, message, image_path) SELECT id, 25, '', '' FROM calendars");
        $this->backfillUnpaidLegacyCalendars();
        $this->pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['2026_11_orders_payments_invoices']);
        $this->pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['2026_12_payment_notifications']);
        $this->pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['2026_12_grouped_order_payments']);
        $this->pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['2026_12_refund_requests']);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function ensureColumn(string $table, string $column, string $definition): void
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $statement->execute([$table, $column]);
        if (!(int) $statement->fetchColumn()) {
            $this->pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        }
    }

    private function ensureIndex(string $table, string $index, string $definition): void
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $statement->execute([$table, $index]);
        if (!(int) $statement->fetchColumn()) {
            $this->pdo->exec("ALTER TABLE `$table` ADD $definition");
        }
    }

    private function backfillUnpaidLegacyCalendars(): void
    {
        $prices = ['leger' => 399, 'standard' => 499, 'pro' => 599];
        $statement = $this->pdo->query("SELECT c.id, c.user_id, c.plan, c.recipient_first_name, c.recipient_last_name, c.recipient_email, u.first_name, u.last_name, u.email, u.billing_type, u.billing_phone, u.billing_company_name, u.billing_siren, u.billing_vat_number, u.billing_address_line1, u.billing_address_line2, u.billing_postal_code, u.billing_city, u.billing_region, u.billing_country_code FROM calendars c JOIN users u ON u.id = c.user_id WHERE c.order_item_id IS NULL ORDER BY c.id");
        $calendars = $statement->fetchAll();

        foreach ($calendars as $calendar) {
            $plan = isset($prices[$calendar['plan']]) ? $calendar['plan'] : 'leger';
            $price = $prices[$plan];
            $this->pdo->beginTransaction();
            try {
                $this->pdo->prepare("INSERT INTO orders (order_reference, user_id, status, payment_status, currency, total_cents, tax_calculation_status, buyer_type, buyer_first_name, buyer_last_name, buyer_email, buyer_phone, buyer_company_name, buyer_siren, buyer_vat_number, buyer_address_line1, buyer_address_line2, buyer_postal_code, buyer_city, buyer_region, buyer_country_code) VALUES (?, ?, 'awaiting_payment', 'not_started', 'EUR', ?, 'unconfigured', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([bin2hex(random_bytes(12)), $calendar['user_id'], $price, $calendar['billing_type'] ?: 'individual', $calendar['first_name'], $calendar['last_name'], $calendar['email'], $calendar['billing_phone'], $calendar['billing_company_name'], $calendar['billing_siren'], $calendar['billing_vat_number'], $calendar['billing_address_line1'], $calendar['billing_address_line2'], $calendar['billing_postal_code'], $calendar['billing_city'], $calendar['billing_region'], $calendar['billing_country_code']]);
                $orderId = (int) $this->pdo->lastInsertId();
                $this->pdo->prepare('INSERT INTO order_items (order_id, item_type, product_code, description, quantity, currency, unit_price_cents, total_cents, recipient_first_name, recipient_last_name, recipient_email) VALUES (?, \'calendar\', ?, ?, 1, \'EUR\', ?, ?, ?, ?, ?)')
                    ->execute([$orderId, $plan, 'Calendrier de l’Avent '.ucfirst($plan), $price, $price, $calendar['recipient_first_name'], $calendar['recipient_last_name'], $calendar['recipient_email']]);
                $orderItemId = (int) $this->pdo->lastInsertId();
                $this->pdo->prepare('UPDATE calendars SET order_item_id = ? WHERE id = ? AND order_item_id IS NULL')->execute([$orderItemId, $calendar['id']]);
                $this->pdo->commit();
            } catch (\Throwable $exception) {
                $this->pdo->rollBack();
                throw $exception;
            }
        }
    }

    private function setting(string $name): string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value) ? trim($value) : '';
    }

    private function booleanSetting(string $name, bool $default): bool
    {
        $value = $this->setting($name);
        if ($value === '') {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }
}
