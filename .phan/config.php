<?php
/**
 * Phan configuration for tangible/wp-connect.
 *
 * Only src/ is analyzed: it's what ships. vendor/ is parsed for signatures.
 */

require_once __DIR__ . '/make-config.php';

return make_phan_config(
    __DIR__ . '/..',
    array(
        'directory_list' => array(
            'src',
            'vendor',
        ),
        'exclude_analysis_directory_list' => array(
            'vendor/',
        ),
        'exclude_file_regex' => array(
            // Parsed already, by path, as the builder's stubs; twice makes every class ambiguous.
            'vendor/php-stubs/',
            // WordPress itself and its test suite are installed for PHPUnit; the stubs cover them.
            'vendor/roots/',
            'vendor/wp-phpunit/',
        ),
    )
);
