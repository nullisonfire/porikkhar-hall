<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Hash Driver
    |--------------------------------------------------------------------------
    |
    | Argon2id is the default for Porikkhar Hall. Bcrypt hashes from any
    | imported data still verify; they are rehashed on login (see below).
    |
    */

    'driver' => env('HASH_DRIVER', 'argon2id'),

    /*
    |--------------------------------------------------------------------------
    | Bcrypt Options
    |--------------------------------------------------------------------------
    */

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        'verify' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Argon2 Options
    |--------------------------------------------------------------------------
    |
    | Memory is in kibibytes. 64 MiB / 3 iterations / 2 threads is a
    | reasonable balance for shared cPanel hosting (limited RAM); tune
    | via env if the host allows more.
    |
    */

    'argon' => [
        'memory' => env('ARGON_MEMORY', 65536),
        'threads' => env('ARGON_THREADS', 2),
        'time' => env('ARGON_TIME', 3),
        'verify' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Rehashing
    |--------------------------------------------------------------------------
    |
    | Transparently upgrade hashes to the current driver/options on login.
    |
    */

    'rehash_on_login' => true,

];
