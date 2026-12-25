<?php

return static function (PDO $pdo, Schema $schema): void {
    foreach (['invoice', 'service_other'] as $table) {
        if (!$schema->hasColumn($table, 'id_payment')) {
            continue;
        }
        try {
            $stmt = $pdo->prepare("SELECT CHARACTER_SET_NAME, COLLATION_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'id_payment'");
            $stmt->execute([$table]);
            $column = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$column || (int) $column['CHARACTER_MAXIMUM_LENGTH'] >= 64) {
                continue;
            }
            $charset = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $column['CHARACTER_SET_NAME']);
            $collation = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $column['COLLATION_NAME']);
            if ($charset === '' || $collation === '') {
                throw new RuntimeException('Unable to determine id_payment charset/collation');
            }
            $pdo->exec("ALTER TABLE `$table` MODIFY `id_payment` VARCHAR(64) CHARACTER SET `$charset` COLLATE `$collation` NULL DEFAULT NULL");
        } catch (Throwable $e) {
            error_log('[db:migration:020_vasetane_id_payment_length:' . $table . '] ' . $e->getMessage());
        }
    }
};
