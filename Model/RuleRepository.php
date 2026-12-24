<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Throwable;

class RuleRepository
{
    private const RULE = 'kramkit_restriction_rule';
    private const HISTORY = 'kramkit_restriction_rule_history';
    private const HISTORY_LIMIT = 20;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function all(bool $activeOnly = false): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->resource->getTableName(self::RULE))
            ->order(['priority ASC', 'id ASC']);
        if ($activeOnly) {
            $select->where('status = ?', 'active');
        }

        return array_map($this->hydrate(...), $connection->fetchAll($select));
    }

    public function find(int $id): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->resource->getTableName(self::RULE))->where('id = ?', $id);
        $row = $connection->fetchRow($select);
        if (!$row) {
            throw new NoSuchEntityException(__('Rule %1 no longer exists.', $id));
        }
        return $this->hydrate($row);
    }

    public function validate(array $definition, int $id = 0): void
    {
        $rules = array_column($this->all(), null, 'id');
        if ($id > 0 && !isset($rules[$id])) {
            throw new NoSuchEntityException(__('Rule %1 no longer exists.', $id));
        }
        $this->checkChanges($rules, [$id => $definition]);
    }

    public function save(array $definition, int $id, int $expectedRevision, int $adminId): array
    {
        if ($id === 0 && $expectedRevision !== 0) {
            throw new LocalizedException(__('New rules must start without a revision.'));
        }

        return $this->write(function (
            AdapterInterface $connection,
            array $rows
        ) use (
            $definition,
            $id,
            $expectedRevision,
            $adminId
        ): array {
            $previous = $id === 0 ? null : $this->atRevision($rows, $id, $expectedRevision);
            $this->checkChanges(array_map($this->hydrate(...), $rows), [$id => $definition]);
            return $this->persist($connection, $definition, $previous, $adminId);
        });
    }

    public function createMany(array $definitions, int $adminId): array
    {
        if (!array_is_list($definitions) || !$definitions) {
            throw new LocalizedException(__('Include at least one rule to create.'));
        }
        return $this->write(function (AdapterInterface $connection, array $rows) use ($definitions, $adminId): array {
            $changes = [];
            foreach ($definitions as $index => $definition) {
                $changes[-1 - $index] = $definition;
            }
            $this->checkChanges(array_map($this->hydrate(...), $rows), $changes);
            $saved = [];
            foreach ($definitions as $definition) {
                $saved[] = $this->persist($connection, $definition, null, $adminId);
            }
            return $saved;
        });
    }

    public function delete(int $id, int $expectedRevision): void
    {
        $this->bulk([['id' => $id, 'revision' => $expectedRevision]], 'delete', 0);
    }

    public function bulk(array $selection, string $status, int $adminId): void
    {
        if (!in_array($status, ['preview', 'active', 'disabled', 'delete'], true)) {
            throw new LocalizedException(__('Choose a valid bulk action.'));
        }
        $revisions = $this->revisions($selection);
        $this->write(function (AdapterInterface $connection, array $rows) use ($revisions, $status, $adminId): void {
            $changes = [];
            foreach ($revisions as $id => $revision) {
                $row = $this->atRevision($rows, $id, $revision);
                $changes[$id] = $status === 'delete' ? null : ['status' => $status] + $this->hydrate($row);
            }
            $this->checkChanges(array_map($this->hydrate(...), $rows), $changes);
            if ($status === 'delete') {
                $connection->delete($this->resource->getTableName(self::RULE), ['id IN (?)' => array_keys($changes)]);
                return;
            }
            foreach ($changes as $id => $definition) {
                if ($rows[$id]['status'] !== $status) {
                    $this->persist($connection, $definition, $rows[$id], $adminId);
                }
            }
        });
    }

    public function history(int $id): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->resource->getTableName(self::HISTORY))
            ->where('id = ?', $id)->order('revision DESC')->limit(self::HISTORY_LIMIT);

        return array_map($this->hydrate(...), $connection->fetchAll($select));
    }

    private function write(callable $operation): mixed
    {
        $connection = $this->resource->getConnection();
        $connection->beginTransaction();
        try {
            // Make the checks and writes against one locked view of rules and their zone references.
            $select = $connection->select()->from($this->resource->getTableName(self::RULE))
                ->order('id ASC')->forUpdate();
            $result = $operation($connection, array_column($connection->fetchAll($select), null, 'id'));
            $connection->commit();
            return $result;
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    private function persist(
        AdapterInterface $connection,
        array $definition,
        ?array $previous,
        int $adminId
    ): array {
        $pending = [
            'name' => $definition['name'],
            'status' => $definition['status'],
            'priority' => $definition['priority'],
            'type' => $definition['type'],
            'revision' => (int)($previous['revision'] ?? 0) + 1,
            'admin_id' => $adminId,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        unset($definition['id']);
        $pending['definition'] = json_encode(
            array_diff_key($definition, $pending),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        );

        $table = $this->resource->getTableName(self::RULE);
        if ($previous === null) {
            $connection->insert($table, $pending);
            $id = (int)$connection->lastInsertId($table);
        } else {
            $id = (int)$previous['id'];
            $connection->insert($this->resource->getTableName(self::HISTORY), $previous);
            $connection->update($table, $pending, ['id = ?' => $id]);
        }
        return $this->hydrate(['id' => $id] + $pending);
    }

    private function revisions(array $selection): array
    {
        if (!array_is_list($selection) || !$selection) {
            throw new LocalizedException(__('Select at least one rule.'));
        }
        $revisions = [];
        foreach ($selection as $entry) {
            $id = $entry['id'] ?? null;
            $revision = $entry['revision'] ?? null;
            if (!is_int($id) || $id < 1 || !is_int($revision) || $revision < 1 || isset($revisions[$id])) {
                throw new LocalizedException(__('Select each existing rule once with its current revision.'));
            }
            $revisions[$id] = $revision;
        }
        ksort($revisions, SORT_NUMERIC);
        return $revisions;
    }

    private function atRevision(array $rows, int $id, int $expectedRevision): array
    {
        $row = $rows[$id] ?? null;
        if (!$row) {
            throw new NoSuchEntityException(__('Rule %1 no longer exists.', $id));
        }
        if ((int)$row['revision'] !== $expectedRevision) {
            throw new LocalizedException(__('This rule has changed. Reload it and try again.'));
        }
        return $row;
    }

    private function checkChanges(array $rules, array $changes): void
    {
        $unavailableZones = [];
        foreach ($changes as $id => $rule) {
            if (isset($rules[$id])) {
                $wasZone = $rules[$id]['type'] === 'zone';
                if ($rule !== null && $wasZone !== ($rule['type'] === 'zone')) {
                    throw new LocalizedException(__('A saved rule or delivery zone must keep its original kind.'));
                }
                if ($wasZone && ($rule === null || $rule['status'] !== 'active')) {
                    $unavailableZones[$id] = $rule === null;
                }
            }
            if ($rule === null) {
                unset($rules[$id]);
            } else {
                $rules[$id] = $rule;
            }
        }

        if ($unavailableZones !== []) {
            foreach ($rules as $rule) {
                foreach ($this->zoneIds($rule) as $zoneId) {
                    if (!isset($unavailableZones[$zoneId])) {
                        continue;
                    }
                    if ($unavailableZones[$zoneId]) {
                        throw new LocalizedException(__('Delivery zone %1 is still used by a saved rule.', $zoneId));
                    }
                    if ($rule['status'] === 'active') {
                        throw new LocalizedException(__('Delivery zone %1 is still used by an active rule.', $zoneId));
                    }
                }
            }
        }
        foreach (array_filter($changes) as $rule) {
            foreach ($this->zoneIds($rule) as $zoneId) {
                $zone = $rules[$zoneId] ?? null;
                if ($zone === null || $zone['type'] !== 'zone') {
                    throw new LocalizedException(__('Choose an existing delivery zone instead of %1.', $zoneId));
                }
                if ($rule['status'] === 'active' && $zone['status'] !== 'active') {
                    throw new LocalizedException(
                        __('Activate delivery zone %1 before using it in an active rule.', $zoneId)
                    );
                }
            }
        }
    }

    private function zoneIds(array $rule): array
    {
        $ids = [];
        foreach ($rule['groups'] ?? [] as $group) {
            foreach ($group['conditions'] ?? [] as $condition) {
                if ($condition['field'] !== 'zone') {
                    continue;
                }
                foreach (explode(',', $condition['value']) as $value) {
                    $ids[(int)$value] = true;
                }
            }
        }
        return array_keys($ids);
    }

    private function hydrate(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'revision' => (int)$row['revision'],
            'name' => $row['name'],
            'status' => $row['status'],
            'priority' => (int)$row['priority'],
            'type' => $row['type'],
            'admin_id' => (int)$row['admin_id'],
            'updated_at' => $row['updated_at'],
        ] + json_decode($row['definition'], true, 512, JSON_THROW_ON_ERROR);
    }
}
