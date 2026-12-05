<?php

function unsafe_sql_fixture(): void
{
    $name = $_GET['name'];
    // ruleid: sodoryar-request-to-sql
    query("SELECT id FROM users WHERE name='".$name."'");
}

function safe_sql_fixture(): void
{
    // ok: sodoryar-request-to-sql
    query('SELECT id FROM users WHERE name=?', [$_GET['name']]);
}

function unsafe_command_fixture(): void
{
    $command = $_POST['command'];
    // ruleid: sodoryar-request-to-execution
    shell_exec($command);
}

function safe_command_fixture(): void
{
    // ok: sodoryar-request-to-execution
    hash('sha256', $_POST['command']);
}

function safe_branch_sql_fixture(): void
{
    $scope = report_branch_sql(1, 'i.branch_id', $_GET['branch']);
    // ok: sodoryar-request-to-sql
    query('SELECT id FROM invoices i WHERE company_id=?'.$scope, [1]);
}

function normalized_input_is_still_untrusted_fixture(): void
{
    $name = ascii_digits($_GET['name']);
    // ruleid: sodoryar-request-to-sql
    query("SELECT id FROM users WHERE name='".$name."'");
}
