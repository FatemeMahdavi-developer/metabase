<?php

namespace App\Domain\Analytics;

use Illuminate\Database\Connection;
use PDOException;
use RuntimeException;

class PostgresReportingAccess
{
    private const MARKER = 'soar.analytics.reporting-role.2026-11-21:';

    public function provision(Connection $connection, string $role, string $password, array $excludedTables): void
    {
        if ($connection->getDriverName() !== 'pgsql' || $connection->pretending()) {
            return;
        }

        if ($role === '' || trim($role) !== $role || strlen($role) > 63 || str_contains($role, "\0")) {
            throw new RuntimeException('ANALYTICS_REPORTING_ROLE must be a nonempty PostgreSQL identifier of at most 63 bytes.');
        }
        if ($password === '' || str_contains($password, "\0")) {
            throw new RuntimeException('Set ANALYTICS_REPORTING_PASSWORD before running the PostgreSQL reporting-role migration.');
        }
        foreach ($excludedTables as $table) {
            if (! is_string($table) || $table === '' || str_contains($table, "\0")) {
                throw new RuntimeException('analytics.reporting.excluded_tables must contain nonempty table names.');
            }
        }

        $connection->transaction(function () use ($connection, $role, $password, $excludedTables): void {
            $database = $this->database($connection);
            $marker = self::MARKER.$database->oid;
            $existing = $connection->selectOne(
                "SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker,
                    (rolname = current_user OR rolname = session_user) AS migration_account
                 FROM pg_roles WHERE rolname = ?",
                [$role],
            );
            if ($existing !== null) {
                if ($existing->marker !== $marker) {
                    throw new RuntimeException("Reporting role [$role] already exists and is not managed by this migration for the current database. Choose a new ANALYTICS_REPORTING_ROLE; unrelated accounts are never modified.");
                }
                if ($existing->migration_account) {
                    throw new RuntimeException('Run the reporting-role migration with an administrator account separate from the reporting role.');
                }
                // PostgreSQL 16 gives a non-superuser creator an ADMIN-only
                // membership automatically. Recreating the role restores it;
                // memberships granting actual role access must not be removed.
                // JSON field lookup also works on servers before PG16, where
                // inherit_option/set_option columns do not exist.
                $membership = $connection->selectOne(
                    "SELECT 1 FROM pg_auth_members m
                     WHERE (m.member = ? OR m.roleid = ?) AND NOT (
                         m.roleid = ? AND m.admin_option
                         AND EXISTS (SELECT 1 FROM pg_roles creator
                             WHERE creator.oid = m.member AND creator.rolname = current_user AND NOT creator.rolsuper)
                         AND COALESCE(to_jsonb(m)->>'inherit_option', 'true') = 'false'
                         AND COALESCE(to_jsonb(m)->>'set_option', 'true') = 'false'
                     ) LIMIT 1",
                    [$existing->oid, $existing->oid, $existing->oid],
                );
                if ($membership !== null) {
                    throw new RuntimeException("Cannot recreate managed reporting role [$role] while it has role memberships. Review those memberships before rerunning this migration.");
                }

                // migrate:fresh drops tables without calling down(); cluster
                // roles survive. Recreate only our marked role, in this outer
                // transaction, so old grants/settings cannot survive the reset.
                // Unexpected ownership or external dependencies abort atomically.
                $this->rollback($connection);
            }

            $identifier = $this->quote($role);
            $pdo = $connection->getPdo();
            // Raw PDO avoids putting a plaintext password into Laravel query logs
            // or a QueryException's rendered SQL. Never rethrow that exception.
            try {
                $pdo->exec("CREATE ROLE $identifier LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT PASSWORD ".$pdo->quote($password));
            } catch (PDOException) {
                throw new RuntimeException('Could not create the reporting role. Run this migration as an administrator permitted to create roles.');
            }
            $connection->statement("COMMENT ON ROLE $identifier IS ".$pdo->quote($marker));

            $relations = $this->relations($connection);
            $blocked = [];
            foreach ($relations as $relation) {
                if (in_array($relation->kind, ['r', 'p', 'v', 'm', 'f'], true) &&
                    (in_array($relation->name, $excludedTables, true) ||
                    in_array($relation->schema.'.'.$relation->name, $excludedTables, true))) {
                    $blocked[(int) $relation->oid] = true;
                }
            }

            // A SELECT on an inheritance/partition parent also exposes its child
            // rows. Exclude the connected family, not just the named relation.
            $inheritance = $connection->select('SELECT inhrelid::bigint AS child, inhparent::bigint AS parent FROM pg_inherits');
            do {
                $changed = false;
                foreach ($inheritance as $edge) {
                    if (isset($blocked[(int) $edge->child]) || isset($blocked[(int) $edge->parent])) {
                        foreach ([(int) $edge->child, (int) $edge->parent] as $oid) {
                            if (! isset($blocked[$oid])) {
                                $blocked[$oid] = true;
                                $changed = true;
                            }
                        }
                    }
                }
            } while ($changed);

            $allowed = array_filter($relations, fn ($relation) => in_array($relation->kind, ['r', 'p'], true) && ! isset($blocked[(int) $relation->oid])
            );

            $connection->statement('GRANT CONNECT ON DATABASE '.$this->quote($database->name)." TO $identifier");
            $schemas = array_unique(array_map(fn ($relation) => $relation->schema, $allowed));
            foreach ($schemas as $schema) {
                $connection->statement('GRANT USAGE ON SCHEMA '.$this->quote($schema)." TO $identifier");
            }
            foreach ($allowed as $relation) {
                $connection->statement('GRANT SELECT ON TABLE '.$this->qualified($relation)." TO $identifier");
            }

            // PUBLIC grants are additive. A per-user REVOKE cannot override
            // them, so abort atomically rather than changing other app accounts.
            $unsafe = $connection->selectOne(
                "SELECT datname AS object FROM pg_database
                 WHERE datname = current_database() AND has_database_privilege(?, oid, 'CREATE')",
                [$role]
            );
            $this->rejectUnsafe($unsafe, 'PUBLIC CREATE access to the database');

            $unsafe = $connection->selectOne(
                "SELECT nspname AS object FROM pg_namespace
                 WHERE left(nspname, 3) <> 'pg_' AND nspname <> 'information_schema'
                   AND has_schema_privilege(?, oid, 'CREATE') LIMIT 1",
                [$role]
            );
            $this->rejectUnsafe($unsafe, 'PUBLIC CREATE access to a schema');

            $blockedIds = implode(',', array_keys($blocked));
            if ($blockedIds !== '') {
                $unsafe = $connection->selectOne(
                    "SELECT format('%I.%I', n.nspname, c.relname) AS object
                     FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                     WHERE c.oid IN ($blockedIds) AND has_any_column_privilege(?, c.oid, 'SELECT') LIMIT 1",
                    [$role]
                );
                $this->rejectUnsafe($unsafe, 'read access to an excluded table');
            }

            // CASE guards prevent ACL functions from running on incompatible relation types.
            $unsafe = $connection->selectOne(
                "SELECT format('%I.%I', n.nspname, c.relname) AS object
                 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE left(n.nspname, 3) <> 'pg_' AND n.nspname <> 'information_schema'
                   AND CASE WHEN c.relkind IN ('r', 'p', 'v', 'm', 'f') THEN
                       (has_any_column_privilege(?, c.oid, 'INSERT')
                         OR has_any_column_privilege(?, c.oid, 'UPDATE')
                         OR has_table_privilege(?, c.oid, 'DELETE, TRUNCATE, REFERENCES, TRIGGER'))
                       ELSE false END
                 LIMIT 1",
                [$role, $role, $role]
            );
            $this->rejectUnsafe($unsafe, 'non-read-only access');

            $unsafe = $connection->selectOne(
                "SELECT format('%I.%I', n.nspname, c.relname) AS object
                 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE left(n.nspname, 3) <> 'pg_' AND n.nspname <> 'information_schema'
                   AND CASE WHEN c.relkind IN ('v', 'm', 'f')
                       THEN has_any_column_privilege(?, c.oid, 'SELECT')
                       ELSE false END LIMIT 1",
                [$role]
            );
            $this->rejectUnsafe($unsafe, 'PUBLIC access to a view, materialized view or foreign table');

            $unsafe = $connection->selectOne(
                "SELECT format('%I.%I', n.nspname, c.relname) AS object
                 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE left(n.nspname, 3) <> 'pg_' AND n.nspname <> 'information_schema'
                   AND CASE WHEN c.relkind = 'S'
                       THEN has_sequence_privilege(?, c.oid, 'USAGE, UPDATE')
                       ELSE false END LIMIT 1",
                [$role]
            );
            $this->rejectUnsafe($unsafe, 'PUBLIC access to advance or modify a sequence');

            $unsafe = $connection->selectOne(
                "SELECT format('%I.%I(%s)', n.nspname, p.proname, pg_get_function_identity_arguments(p.oid)) AS object
                 FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                 WHERE left(n.nspname, 3) <> 'pg_' AND n.nspname <> 'information_schema'
                   AND p.prosecdef AND has_function_privilege(?, p.oid, 'EXECUTE') LIMIT 1",
                [$role]
            );
            $this->rejectUnsafe($unsafe, 'PUBLIC access to a SECURITY DEFINER routine');
        });
    }

    public function rollback(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'pgsql' || $connection->pretending()) {
            return;
        }

        $connection->transaction(function () use ($connection): void {
            $marker = self::MARKER.$this->database($connection)->oid;
            // Resolve the exact account we created even if .env was changed.
            $roles = $connection->select(
                "SELECT rolname FROM pg_roles WHERE shobj_description(oid, 'pg_authid') = ?",
                [$marker]
            );
            if (count($roles) > 1) {
                throw new RuntimeException('More than one managed reporting role was found. Resolve the duplicate role markers before rollback.');
            }
            if ($roles === []) {
                return;
            }

            $identifier = $this->quote($roles[0]->rolname);
            foreach ($this->relations($connection) as $relation) {
                $type = $relation->kind === 'S' ? 'SEQUENCE' : 'TABLE';
                $connection->statement("REVOKE ALL PRIVILEGES ON $type ".$this->qualified($relation)." FROM $identifier");
            }
            $schemas = $connection->select("SELECT nspname FROM pg_namespace WHERE left(nspname, 3) <> 'pg_' AND nspname <> 'information_schema'");
            foreach ($schemas as $schema) {
                $connection->statement('REVOKE ALL PRIVILEGES ON SCHEMA '.$this->quote($schema->nspname)." FROM $identifier");
            }
            $connection->statement('REVOKE ALL PRIVILEGES ON DATABASE '.$this->quote($this->database($connection)->name)." FROM $identifier");
            // No DROP OWNED/CASCADE: unexpected ownership or grants elsewhere
            // must stop rollback without deleting application objects.
            $connection->statement("DROP ROLE $identifier");
        });
    }

    private function database(Connection $connection): object
    {
        return $connection->selectOne('SELECT datname AS name, oid::text AS oid FROM pg_database WHERE datname = current_database()');
    }

    private function relations(Connection $connection): array
    {
        return $connection->select(
            "SELECT c.oid::bigint AS oid, n.nspname AS schema, c.relname AS name, c.relkind AS kind
             FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE left(n.nspname, 3) <> 'pg_' AND n.nspname <> 'information_schema'
               AND c.relkind IN ('r', 'p', 'v', 'm', 'f', 'S')
             ORDER BY n.nspname, c.relname"
        );
    }

    private function rejectUnsafe(?object $object, string $reason): void
    {
        if ($object !== null) {
            throw new RuntimeException("Cannot restrict the reporting role: $reason on [{$object->object}]. Review PUBLIC privileges with your DBA; no existing account privileges have been changed.");
        }
    }

    private function qualified(object $relation): string
    {
        return $this->quote($relation->schema).'.'.$this->quote($relation->name);
    }

    private function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
