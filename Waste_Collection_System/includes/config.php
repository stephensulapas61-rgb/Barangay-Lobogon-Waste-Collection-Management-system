<?php

define('WCS_DB_HOST', getenv('WCS_DB_HOST') ?: '127.0.0.1');
define('WCS_DB_NAME', getenv('WCS_DB_NAME') ?: 'waste_collection_system');
define('WCS_DB_USER', getenv('WCS_DB_USER') ?: 'root');
define('WCS_DB_PASSWORD', getenv('WCS_DB_PASSWORD') ?: '');

if (!preg_match('/^[A-Za-z0-9_]+$/', WCS_DB_NAME)) {
    throw new RuntimeException('WCS_DB_NAME may contain only letters, numbers, and underscores.');
}
