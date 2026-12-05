<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1 tenancy tables, exactly as specified in docs/DOMAIN_MODEL.md §3.
 * Raw SQL keeps CHECK constraints, partial and composite indexes explicit.
 */
return new class extends Migration
{
    private const SLUG_CHECK = "slug ~ '^[a-z0-9]([a-z0-9-]{0,38}[a-z0-9])?$'";

    public function up(): void
    {
        $slug = self::SLUG_CHECK;

        DB::statement(<<<SQL
            CREATE TABLE organizations (
                id uuid PRIMARY KEY,
                name varchar(120) NOT NULL CONSTRAINT organizations_name_not_blank CHECK (length(trim(name)) > 0),
                slug varchar(40) NOT NULL CONSTRAINT organizations_slug_format CHECK ({$slug}),
                version integer NOT NULL DEFAULT 1 CONSTRAINT organizations_version_positive CHECK (version >= 1),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX organizations_slug_unique ON organizations (slug)');
        DB::statement('CREATE INDEX organizations_name_id_index ON organizations (name, id)');

        DB::statement(<<<'SQL'
            CREATE TABLE memberships (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                user_id uuid NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                role varchar(16) NOT NULL CONSTRAINT memberships_role_valid CHECK (role IN ('owner', 'admin', 'editor', 'viewer')),
                version integer NOT NULL DEFAULT 1 CONSTRAINT memberships_version_positive CHECK (version >= 1),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX memberships_organization_user_unique ON memberships (organization_id, user_id)');
        DB::statement('CREATE INDEX memberships_user_id_index ON memberships (user_id)');
        DB::statement("CREATE INDEX memberships_owners_index ON memberships (organization_id) WHERE role = 'owner'");

        DB::statement(<<<SQL
            CREATE TABLE projects (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                name varchar(120) NOT NULL CONSTRAINT projects_name_not_blank CHECK (length(trim(name)) > 0),
                slug varchar(40) NOT NULL CONSTRAINT projects_slug_format CHECK ({$slug}),
                description text NULL CONSTRAINT projects_description_length CHECK (char_length(description) <= 1000),
                version integer NOT NULL DEFAULT 1 CONSTRAINT projects_version_positive CHECK (version >= 1),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                deleted_at timestamptz(6) NULL,
                CONSTRAINT projects_id_organization_unique UNIQUE (id, organization_id)
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX projects_organization_slug_unique ON projects (organization_id, slug) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX projects_organization_name_id_index ON projects (organization_id, name, id) WHERE deleted_at IS NULL');

        DB::statement(<<<SQL
            CREATE TABLE environments (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                project_id uuid NOT NULL,
                name varchar(120) NOT NULL CONSTRAINT environments_name_not_blank CHECK (length(trim(name)) > 0),
                slug varchar(40) NOT NULL CONSTRAINT environments_slug_format CHECK ({$slug}),
                description text NULL CONSTRAINT environments_description_length CHECK (char_length(description) <= 1000),
                version integer NOT NULL DEFAULT 1 CONSTRAINT environments_version_positive CHECK (version >= 1),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                deleted_at timestamptz(6) NULL,
                CONSTRAINT environments_id_organization_unique UNIQUE (id, organization_id),
                CONSTRAINT environments_project_fk FOREIGN KEY (project_id, organization_id)
                    REFERENCES projects (id, organization_id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX environments_project_slug_unique ON environments (project_id, slug) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX environments_project_name_id_index ON environments (project_id, name, id) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX environments_organization_id_index ON environments (organization_id)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS environments');
        DB::statement('DROP TABLE IF EXISTS projects');
        DB::statement('DROP TABLE IF EXISTS memberships');
        DB::statement('DROP TABLE IF EXISTS organizations');
    }
};
