<?php
/**
 * Lightweight PSR-4-ish autoloader for PgCache classes stored in kebab-case files.
 */

spl_autoload_register( static function ( $class ) {
    $prefix = 'PgCache\\';
    if ( strpos( $class, $prefix ) !== 0 ) {
        return;
    }

    $relative = substr( $class, strlen( $prefix ) );
    $file     = 'class-' . strtolower( preg_replace( '/(?<!^)[A-Z]/', '-$0', $relative ) ) . '.php';
    $path     = __DIR__ . '/' . $file;

    if ( file_exists( $path ) ) {
        require_once $path;
    }
} );
