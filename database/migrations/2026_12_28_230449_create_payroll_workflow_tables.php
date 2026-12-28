<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE payroll_directory (
 employer_id bigint NOT NULL REFERENCES employers,
 employee_id bigint NOT NULL,
 detail text NOT NULL,
 revision integer NOT NULL,
 actor bigint NOT NULL,
 updated_at timestamptz NOT NULL DEFAULT now(),
 PRIMARY KEY(employer_id,employee_id)
);
CREATE TABLE payroll_policies (
 employer_id bigint PRIMARY KEY REFERENCES employers,
 reviewer bigint,
 approver bigint NOT NULL,
 finance bigint NOT NULL,
 template text,
 actor bigint NOT NULL,
 revision integer NOT NULL,
 updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE payroll_requests (
 reviewer bigint,
 id uuid PRIMARY KEY,
 employer_id bigint NOT NULL REFERENCES employers,
 starts date NOT NULL,
 ends date NOT NULL,
 maker bigint NOT NULL,
 approver bigint NOT NULL,
 finance bigint NOT NULL,
 state text NOT NULL CHECK (state IN ('review','pending','returned','withdrawn','approved','exported','paid')),
 payload text NOT NULL,
 net bigint NOT NULL,
 run_id uuid UNIQUE REFERENCES payruns,
 reference text,
 created_at timestamptz NOT NULL DEFAULT now(),
 CHECK (maker <> approver),
 UNIQUE (employer_id,reference)
);
CREATE UNIQUE INDEX payroll_pending ON payroll_requests(employer_id) WHERE state IN ('review','pending');
CREATE TABLE payroll_events (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
 request_id uuid NOT NULL REFERENCES payroll_requests,
 actor bigint NOT NULL,
 action text NOT NULL,
 note text,
 created_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE payroll_filings (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
 employer_id bigint NOT NULL REFERENCES employers,
 month char(7) NOT NULL,
 agency text NOT NULL,
 actor bigint NOT NULL,
 reference text NOT NULL,
 fingerprint char(64) NOT NULL,
 created_at timestamptz NOT NULL DEFAULT now(),
 UNIQUE(employer_id,month,agency,fingerprint)
);
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE payroll_filings, payroll_events, payroll_requests, payroll_policies, payroll_directory');
    }
};
