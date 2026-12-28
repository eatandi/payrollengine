<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE regulations ADD COLUMN formulas jsonb NOT NULL DEFAULT '[]';
CREATE TABLE employee_access (
 employer_id bigint NOT NULL REFERENCES employers,
 employee text NOT NULL,
 token_hash char(64) NOT NULL UNIQUE,
 expires_at timestamptz NOT NULL,
 PRIMARY KEY(employer_id,employee)
);
CREATE INDEX employee_slips ON payslips(employee,run_id);
CREATE INDEX employer_period_end ON payruns(employer_id,ends);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX employee_slips, employer_period_end; DROP TABLE employee_access; ALTER TABLE regulations DROP COLUMN formulas;');
    }
};
