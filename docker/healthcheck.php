<?php

// Gesundheitsprüfung im Container: Web antwortet auf /up; Queue/Scheduler: Prozess lebt
$role = getenv('PORTFLOW_ROLE') ?: 'web';
if ($role !== 'web') {
    exit(0);
}
$ctx = stream_context_create(['http' => ['timeout' => 4, 'ignore_errors' => true]]);
$res = @file_get_contents('http://127.0.0.1/up', false, $ctx);
exit($res !== false && str_contains($http_response_header[0] ?? '', '200') ? 0 : 1);
