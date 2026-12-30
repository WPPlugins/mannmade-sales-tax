<?php
/**
 * Signed data packages (guardrail 6). mannmade.us signs a small manifest
 * with its Ed25519 licensing key (ADR-0012); the manifest carries the
 * sha256 of the gzipped payload. A site accepts a payload only when the
 * signature verifies against a key it ships with AND the payload hashes to
 * what the manifest says. Anything else is rejected and the last good data
 * stays in place.
 *
 * Manifest (JSON, signed exactly as stored):
 *   kind 'mmi-tax-package', name ('WI' … or 'global'), version, format,
 *   sha256 (hex, of the gzipped payload bytes), bytes, built_at, kid
 *
 * The 'kind' field keeps a package signature from ever being mistaken for a
 * license claim and vice versa.
 *
 * @package MannMade\SalesTax\Engine
 */

namespace MannMade\SalesTax\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Package {

	const KIND   = 'mmi-tax-package';
	/** The format the US state builder writes. */
	const FORMAT = 1;
	/** Formats this engine reads (format 2: ADR-0014, country packages). */
	const FORMATS = array( 1, 2 );

	/**
	 * @param array<string,string> $public_keys kid => base64 Ed25519 public key.
	 * @return array The verified manifest.
	 * @throws \RuntimeException When anything does not check out.
	 */
	public static function verify( string $manifest_json, string $sig_b64, string $payload_gz, array $public_keys ): array {
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			throw new \RuntimeException( 'sodium is not available' );
		}
		$manifest = json_decode( $manifest_json, true );
		if ( ! is_array( $manifest ) || ( $manifest['kind'] ?? '' ) !== self::KIND ) {
			throw new \RuntimeException( 'not a tax package manifest' );
		}
		if ( ! in_array( (int) ( $manifest['format'] ?? 0 ), self::FORMATS, true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text goes to the log and the status line, escaped where it is shown.
			throw new \RuntimeException( 'unsupported package format ' . ( $manifest['format'] ?? '?' ) );
		}
		$pk  = base64_decode( (string) ( $public_keys[ $manifest['kid'] ?? '' ] ?? '' ), true );
		$sig = base64_decode( $sig_b64, true );
		if ( ! $pk || ! $sig || strlen( $pk ) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen( $sig ) !== SODIUM_CRYPTO_SIGN_BYTES ) {
			throw new \RuntimeException( 'unknown signing key or malformed signature' );
		}
		if ( ! sodium_crypto_sign_verify_detached( $sig, $manifest_json, $pk ) ) {
			throw new \RuntimeException( 'signature does not verify' );
		}
		if ( ! hash_equals( (string) $manifest['sha256'], hash( 'sha256', $payload_gz ) ) ) {
			throw new \RuntimeException( 'payload does not match the signed hash' );
		}
		return $manifest;
	}

	/**
	 * Streams a gzipped NDJSON payload file: first the header (section
	 * 'header'), then every row. Memory stays flat however large the state.
	 *
	 * @return \Generator<int,array{0:string,1:array}> [section, row]
	 * @throws \RuntimeException
	 */
	public static function stream( string $path ): \Generator {
		$fh = @gzopen( $path, 'rb' );
		if ( ! $fh ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text goes to the log and the status line, escaped where it is shown.
			throw new \RuntimeException( 'cannot open package ' . basename( $path ) );
		}
		try {
			$header = json_decode( (string) gzgets( $fh ), true );
			if ( ! is_array( $header ) || ! in_array( (int) ( $header['format'] ?? 0 ), self::FORMATS, true ) ) {
				throw new \RuntimeException( 'payload is not a package format this plugin reads' );
			}
			yield array( 'header', $header );
			while ( ( $line = gzgets( $fh ) ) !== false ) {
				$row = json_decode( $line, true );
				if ( ! is_array( $row ) || ! is_string( $row[0] ?? null ) ) {
					throw new \RuntimeException( 'malformed package row' );
				}
				$section = array_shift( $row );
				yield array( $section, $row );
			}
		} finally {
			gzclose( $fh );
		}
	}

	/**
	 * Whole payload as one array (header fields plus a list per section).
	 * For tests and small payloads such as the codes package.
	 *
	 * @throws \RuntimeException
	 */
	public static function decode_file( string $path ): array {
		$data = array();
		foreach ( self::stream( $path ) as list( $section, $row ) ) {
			if ( $section === 'header' ) {
				$data += $row;
			} elseif ( $section === 'sets' ) {
				$data['sets'][ $row[0] ] = $row[1];
			} else {
				$data[ $section ][] = $row;
			}
		}
		return $data;
	}

	/**
	 * Server side and tests: writes an array-form payload as gzipped NDJSON.
	 * List-valued keys become sections; everything else goes in the header.
	 */
	public static function write( string $path, array $payload ): void {
		$fh = gzopen( $path, 'wb9' );
		if ( ! $fh ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text goes to the log and the status line, escaped where it is shown.
			throw new \RuntimeException( 'cannot write package ' . basename( $path ) );
		}
		$sections = array( 'sets', 'jurisdictions', 'rates', 'regions', 'zip5', 'zip4', 'address', 'taxability', 'rules', 'nexus', 'codes', 'schemes' );
		$header   = array_diff_key( $payload, array_flip( $sections ) );
		gzwrite( $fh, json_encode( $header ) . "\n" );
		foreach ( $sections as $section ) {
			foreach ( $payload[ $section ] ?? array() as $key => $row ) {
				$line = $section === 'sets' ? array( $section, $key, $row ) : array_merge( array( $section ), $row );
				gzwrite( $fh, json_encode( $line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ) . "\n" );
			}
		}
		gzclose( $fh );
	}

	/** Server side: the manifest for a payload, ready to sign. */
	public static function manifest( string $name, string $version, string $payload_gz, string $built_at, int $format = self::FORMAT ): array {
		return array(
			'kind'     => self::KIND,
			'name'     => $name,
			'version'  => $version,
			'format'   => $format,
			'sha256'   => hash( 'sha256', $payload_gz ),
			'bytes'    => strlen( $payload_gz ),
			'built_at' => $built_at,
		);
	}
}
