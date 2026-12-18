<?php
return [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'name' => getenv('DB_NAME') ?: 'leaf_reader',
    'user' => getenv('DB_USER') ?: 'root',
    'password' => getenv('DB_PASSWORD') ?: '',
    'access_password' => getenv('READER_PASSWORD') ?: '',
    'admin_password' => getenv('ADMIN_PASSWORD') ?: (getenv('READER_PASSWORD') ?: ''),
];
