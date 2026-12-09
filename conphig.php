<?php
/*
   Copyright 2025-2025 Bo Zimmerman

   Licensed under the Apache License, Version 2.0 (the "License");
   you may not use this file except in compliance with the License.
   You may obtain a copy of the License at

	   http://www.apache.org/licenses/LICENSE-2.0

   Unless required by applicable law or agreed to in writing, software
   distributed under the License is distributed on an "AS IS" BASIS,
   WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
   See the License for the specific language governing permissions and
   limitations under the License.
*/
/**
 * conphig.php
 */

return [
    'version' => '1.0.0',
    'admin_password' => 'PASSWORD',  // please change this
    'db' => [
        'type'     => 'sqlite', // sqlite or mysql
        'host'     => 'localhost',        // MySQL host
        'port'     => 3306,               // Optional: MySQL port
        'name'     => 'codephacts',      // Database name
        'user'     => 'root',           // DB username
        'pass'     => 'secretpassword',   // DB password
        'charset'  => 'utf8',          // Recommended charset
        'path'     => __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'codephacts.db', // sql lite path
    ],
    'stale_timeout' => 1000,
    'server' => [
        'port' => 8088,
        'host' => 'localhost'
    ],

    // Brute-force protection for the admin login page. Failed attempts are
    // tracked per client IP; after max_attempts failures inside the window the
    // client is locked out. Repeated lockouts escalate up to max_lockout_seconds.
    'login_throttle' => [
        'enabled'             => true,
        'max_attempts'        => 5,
        'window_seconds'      => 900,   // observation window (15 minutes)
        'lockout_seconds'     => 900,   // first lockout (15 minutes)
        'max_lockout_seconds' => 3600,  // escalation cap (1 hour)
        'escalate'            => true,  // double the lockout on repeat offences
        'trust_proxy'         => false, // true only behind a trusted reverse proxy
        'state_dir'           => null,  // defaults to system temp
    ],
    
    "not_code_lines" => ["text", "xml", "json", "css", "html", "properties"],
    "not_code_statements" => [],
    
    'tables' => [
        'projects'      => 'projects',
        'statistics' => 'statistics',
        'commits'       => 'commits'
    ]
];
