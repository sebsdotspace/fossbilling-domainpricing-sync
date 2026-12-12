<?php

declare(strict_types=1);

namespace Box\Mod\Domainpricing;

use Doctrine\DBAL\Connection;
use Box\Mod\Domainpricing\Compat\InformationException;

require_once __DIR__ . '/CoreCompatibility.php';

final class Redemption
{
    private const EXTENSION = 'mod_domainpricing';
    private const KEY_PREFIX = 'redemption_';

    public function __construct(private readonly Connection $db)
    {
    }

    public function readForRegistrar(int $registrarId, bool $testMode): array
    {
        $values = $this->db->fetchAllKeyValue(
            'SELECT meta_key, meta_value FROM extension_meta WHERE extension = ? AND rel_type = ? AND rel_id = ?',
            [self::EXTENSION, self::environment($testMode), (string) $registrarId]
        );

        $terms = [];
        foreach ($values as $key => $value) {
            if (str_starts_with($key, self::KEY_PREFIX)) {
                $terms[(int) substr($key, strlen(self::KEY_PREFIX))] = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $terms;
    }

    public function listCurrent(): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT t.tld, r.name AS registrar, r.test_mode, m.meta_value, m.updated_at
               FROM tld t
               JOIN tld_registrar r ON r.id = t.tld_registrar_id
               JOIN extension_meta m ON m.rel_id = CAST(r.id AS CHAR)
                 AND m.rel_type = CASE WHEN r.test_mode = 1 THEN 'registrar_test' ELSE 'registrar_live' END
                 AND m.meta_key = CONCAT(?, t.id)
              WHERE m.extension = ? AND t.active = 1
              ORDER BY r.name, t.tld",
            [self::KEY_PREFIX, self::EXTENSION]
        );

        foreach ($rows as &$row) {
            $row['terms'] = json_decode($row['meta_value'], true, flags: JSON_THROW_ON_ERROR);
            unset($row['meta_value']);
        }

        return array_values(array_filter($rows, static fn (array $row): bool => $row['terms']['tld'] === $row['tld']));
    }

    public function write(int $registrarId, bool $testMode, int $tldId, ?array $previous, array $terms): void
    {
        // The caller holds the registrar row lock for the enclosing price transaction.
        $scope = [
            'extension' => self::EXTENSION,
            'rel_type' => self::environment($testMode),
            'rel_id' => (string) $registrarId,
            'meta_key' => self::KEY_PREFIX . $tldId,
        ];
        $stored = $this->db->fetchOne(
            'SELECT meta_value FROM extension_meta WHERE extension = ? AND rel_type = ? AND rel_id = ? AND meta_key = ? FOR UPDATE',
            array_values($scope)
        );
        $current = $stored === false ? null : json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
        if ($current !== $previous) {
            throw new InformationException('The TLD redemption terms changed. Generate a new preview.');
        }
        if ($current === $terms) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $values = ['meta_value' => json_encode($terms, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'updated_at' => $now];
        if ($stored === false) {
            $this->db->insert('extension_meta', $scope + $values + ['created_at' => $now]);
        } else {
            $this->db->update('extension_meta', $values, $scope);
        }
    }

    private static function environment(bool $testMode): string
    {
        return $testMode ? 'registrar_test' : 'registrar_live';
    }
}
