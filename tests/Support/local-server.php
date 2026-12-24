<?php

declare(strict_types=1);

/**
 * A server on a free local port, printed as the first line: `tls` with a
 * certificate nobody knows, or `plain`, which hangs up on a TLS handshake like
 * a gRPC server without TLS.
 */
$context = stream_context_create();
if (($argv[1] ?? '') === 'tls') {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 1), $certificate);
    openssl_pkey_export($key, $privateKey);
    $file = tempnam(sys_get_temp_dir(), 'tls');
    file_put_contents($file, $certificate . $privateKey);
    register_shutdown_function(static fn () => unlink($file));
    $context = stream_context_create(['ssl' => ['local_cert' => $file]]);
}

$server = stream_socket_server((($argv[1] ?? '') === 'tls' ? 'ssl' : 'tcp') . '://127.0.0.1:0', $errno, $error, context: $context);
echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT), "\n";

$endsAt = time() + 20;
while (time() < $endsAt) {
    $connection = @stream_socket_accept($server, 1);
    if ($connection !== false) {
        fclose($connection);
    }
}
