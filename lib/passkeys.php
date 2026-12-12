<?php
/**
 * Classic Command: passkey login (WebAuthn), with no outside libraries.
 *
 * Only public keys are stored, in the manager's storage under the name "passkeys":
 *   user  - the random user handle every passkey of this manager is made with
 *   creds - credential id (base64url) => name, alg, key, count, created, used
 *   off   - present when password login is turned off: a hash of the password hash
 *           at that moment, so running setup again (a new password) turns it back on
 *
 * Signatures are checked with OpenSSL (ES256, RS256) or sodium (EdDSA). Attestation is
 * not requested ("none"): the manager trusts a passkey because you added it while
 * logged in, not because of who made the authenticator.
 *
 * @package ClassicCommand
 * @license GPL-2.0-or-later
 */

/** Base64url without padding, as WebAuthn uses. */
function cpm_b64u( $bin ) {
	return rtrim( strtr( base64_encode( (string) $bin ), '+/', '-_' ), '=' );
}

function cpm_b64u_dec( $text ) {
	$text = strtr( (string) $text, '-_', '+/' );
	$bin  = base64_decode( $text . str_repeat( '=', ( 4 - strlen( $text ) % 4 ) % 4 ), true );
	if ( false === $bin ) {
		throw new RuntimeException( 'The passkey answer was garbled (bad base64).' );
	}
	return $bin;
}

/**
 * A minimal CBOR reader: unsigned and negative integers, byte and text strings, arrays,
 * maps, true, false and null, all with definite lengths (WebAuthn uses nothing else).
 * $pos moves past what was read, so data after a value (as in authenticator data) can be found.
 */
function cpm_cbor( $bin, &$pos, $depth = 0 ) {
	if ( $depth > 16 || $pos >= strlen( $bin ) ) {
		throw new RuntimeException( 'The passkey answer was garbled (CBOR).' );
	}
	$byte  = ord( $bin[ $pos++ ] );
	$major = $byte >> 5;
	$info  = $byte & 31;
	if ( $info < 24 ) {
		$n = $info;
	} elseif ( $info <= 27 ) {
		$size = 1 << ( $info - 24 );
		if ( $pos + $size > strlen( $bin ) ) {
			throw new RuntimeException( 'The passkey answer was garbled (CBOR length).' );
		}
		$n = 0;
		for ( $i = 0; $i < $size; $i++ ) {
			$n = $n * 256 + ord( $bin[ $pos++ ] );
		}
	} else {
		throw new RuntimeException( 'The passkey answer used CBOR this manager does not read.' );
	}
	switch ( $major ) {
		case 0:
			return $n;
		case 1:
			return -1 - $n;
		case 2:
		case 3:
			if ( $pos + $n > strlen( $bin ) ) {
				throw new RuntimeException( 'The passkey answer was garbled (CBOR string).' );
			}
			$s    = substr( $bin, $pos, $n );
			$pos += $n;
			return $s;
		case 4:
			$out = array();
			for ( $i = 0; $i < $n; $i++ ) {
				$out[] = cpm_cbor( $bin, $pos, $depth + 1 );
			}
			return $out;
		case 5:
			$out = array();
			for ( $i = 0; $i < $n; $i++ ) {
				$k = cpm_cbor( $bin, $pos, $depth + 1 );
				if ( ! is_int( $k ) && ! is_string( $k ) ) {
					throw new RuntimeException( 'The passkey answer was garbled (CBOR map key).' );
				}
				$out[ $k ] = cpm_cbor( $bin, $pos, $depth + 1 );
			}
			return $out;
		case 7:
			if ( 20 === $info ) {
				return false;
			}
			if ( 21 === $info ) {
				return true;
			}
			if ( 22 === $info ) {
				return null;
			}
	}
	throw new RuntimeException( 'The passkey answer used CBOR this manager does not read.' );
}

/* ----------------------------------------------------------------------
 * Where passkeys work
 * -------------------------------------------------------------------- */

function cpm_pk_https() {
	return ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'];
}

/** The host name the page was opened with, lower case, without a port. */
function cpm_pk_host() {
	$host = strtolower( isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : '' );
	if ( '' !== $host && '[' === $host[0] ) {
		return $host; // an IPv6 address; passkeys can't use it anyway
	}
	$colon = strrpos( $host, ':' );
	return false === $colon ? $host : substr( $host, 0, $colon );
}

/** The page's origin, as the browser reports it in each passkey answer. */
function cpm_pk_origin() {
	$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) $_SERVER['HTTP_HOST'] ) : '';
	$https = cpm_pk_https();
	// Browsers leave out the default port.
	if ( ( $https && ':443' === substr( $host, -4 ) ) || ( ! $https && ':80' === substr( $host, -3 ) ) ) {
		$host = substr( $host, 0, strrpos( $host, ':' ) );
	}
	return ( $https ? 'https://' : 'http://' ) . $host;
}

/**
 * The domain passkeys belong to: config.php's passkey_domain when the page's host is that
 * domain or under it (so one passkey works for manager.example.com and example.com),
 * otherwise the page's host.
 */
function cpm_pk_rp_id() {
	$host = cpm_pk_host();
	$want = strtolower( trim( (string) cpm_config( 'passkey_domain' ), ' .' ) );
	if ( '' !== $want && ( $host === $want || substr( $host, -strlen( $want ) - 1 ) === '.' . $want ) ) {
		return $want;
	}
	return $host;
}

/** Why passkeys can't work on this page, or '' when they can. */
function cpm_pk_unavailable() {
	$host = cpm_pk_host();
	if ( '' === $host ) {
		return 'The page address has no host name.';
	}
	if ( filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) ) {
		return 'Passkeys need a domain name. This page was opened by IP address (' . $host . '), and browsers only make passkeys for names.';
	}
	if ( ! cpm_pk_https() && 'localhost' !== $host && '.localhost' !== substr( $host, -10 ) ) {
		return 'Passkeys need HTTPS. This page was opened over plain HTTP, and browsers only allow passkeys on secure pages (or on localhost).';
	}
	if ( ! function_exists( 'openssl_verify' ) ) {
		return "PHP's OpenSSL extension is missing, so passkey signatures can't be checked.";
	}
	return '';
}

/* ----------------------------------------------------------------------
 * Stored passkeys and the password switch
 * -------------------------------------------------------------------- */

function cpm_pk_data() {
	$d = (array) cpm_store()->get( 'passkeys', array() );
	if ( empty( $d['creds'] ) || ! is_array( $d['creds'] ) ) {
		$d['creds'] = array();
	}
	return $d;
}

function cpm_pk_save( array $d ) {
	cpm_store()->set( 'passkeys', $d );
}

/** The passkeys made for the domain this page uses (a passkey only works on its own domain). */
function cpm_pk_creds_here() {
	$rp  = cpm_pk_rp_id();
	$out = array();
	foreach ( cpm_pk_data()['creds'] as $id => $c ) {
		if ( isset( $c['rp'] ) && $c['rp'] === $rp ) {
			$out[ $id ] = $c;
		}
	}
	return $out;
}

function cpm_pk_off_token() {
	return hash( 'sha256', 'password-off|' . (string) cpm_config( 'password_hash' ) );
}

/** Whether password login is turned off by the switch on the Login page (config.php can override it). */
function cpm_pk_password_switched_off() {
	$d = cpm_pk_data();
	return ! empty( $d['off'] ) && hash_equals( cpm_pk_off_token(), (string) $d['off'] ) && $d['creds'];
}

/** Whether config.php forces password login on ('password_login' => true): the way back in after losing every passkey. */
function cpm_pk_password_forced() {
	return true === cpm_config( 'password_login' );
}

function cpm_password_login_allowed() {
	return cpm_pk_password_forced() || ! cpm_pk_password_switched_off();
}

function cpm_pk_set_password_off( $off ) {
	$d = cpm_pk_data();
	if ( $off ) {
		$d['off'] = cpm_pk_off_token();
	} else {
		unset( $d['off'] );
	}
	cpm_pk_save( $d );
}

/* ----------------------------------------------------------------------
 * Adding a passkey
 * -------------------------------------------------------------------- */

/** The supported signature types, best first: COSE number => name. */
function cpm_pk_algs() {
	$algs = array( -7 => 'ES256' );
	if ( function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
		$algs[-8] = 'EdDSA';
	}
	$algs[-257] = 'RS256';
	return $algs;
}

/** Options for navigator.credentials.create(), with a new challenge kept in the session. */
function cpm_pk_creation_options() {
	$d = cpm_pk_data();
	if ( empty( $d['user'] ) ) {
		$d['user'] = cpm_b64u( random_bytes( 16 ) );
		cpm_pk_save( $d );
	}
	$challenge                = random_bytes( 32 );
	$_SESSION['pk_reg']       = array( 'challenge' => cpm_b64u( $challenge ), 'time' => time(), 'rp' => cpm_pk_rp_id() );
	$exclude                  = array();
	foreach ( cpm_pk_creds_here() as $id => $c ) {
		$exclude[] = array( 'type' => 'public-key', 'id' => $id );
	}
	$params = array();
	foreach ( array_keys( cpm_pk_algs() ) as $alg ) {
		$params[] = array( 'type' => 'public-key', 'alg' => $alg );
	}
	return array(
		'rp'                     => array( 'id' => cpm_pk_rp_id(), 'name' => 'Classic Command' ),
		'user'                   => array( 'id' => $d['user'], 'name' => 'Classic Command (' . cpm_pk_rp_id() . ')', 'displayName' => 'Classic Command' ),
		'challenge'              => cpm_b64u( $challenge ),
		'pubKeyCredParams'       => $params,
		'timeout'                => 120000,
		'attestation'            => 'none',
		'authenticatorSelection' => array( 'residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required' ),
		'excludeCredentials'     => $exclude,
	);
}

/** Check clientDataJSON against the challenge kept in the session. Returns the raw JSON. */
function cpm_pk_client_data( $b64, $type, $challenge ) {
	$raw = cpm_b64u_dec( $b64 );
	$c   = json_decode( $raw, true );
	if ( ! is_array( $c ) ) {
		throw new RuntimeException( 'The passkey answer was garbled (client data).' );
	}
	if ( ! isset( $c['type'] ) || $type !== $c['type'] ) {
		throw new RuntimeException( 'The passkey answer was for something else (' . ( isset( $c['type'] ) ? $c['type'] : 'no type' ) . ').' );
	}
	if ( ! isset( $c['challenge'] ) || ! is_string( $c['challenge'] ) || ! hash_equals( $challenge, $c['challenge'] ) ) {
		throw new RuntimeException( 'The passkey answer was for an old or different request. Try again.' );
	}
	if ( ! isset( $c['origin'] ) || cpm_pk_origin() !== $c['origin'] ) {
		throw new RuntimeException( 'The passkey answer came from ' . ( isset( $c['origin'] ) ? $c['origin'] : 'an unknown page' ) . ', not ' . cpm_pk_origin() . '.' );
	}
	if ( ! empty( $c['crossOrigin'] ) ) {
		throw new RuntimeException( 'The passkey answer came from a page inside another site.' );
	}
	return $raw;
}

/** Split authenticator data and check the domain hash and the flags (user present and verified). */
function cpm_pk_auth_data( $bin, $rp ) {
	if ( strlen( $bin ) < 37 ) {
		throw new RuntimeException( 'The passkey answer was garbled (authenticator data).' );
	}
	if ( ! hash_equals( hash( 'sha256', $rp, true ), substr( $bin, 0, 32 ) ) ) {
		throw new RuntimeException( 'The passkey answer is for a different domain than ' . $rp . '.' );
	}
	$flags = ord( $bin[32] );
	if ( ! ( $flags & 1 ) ) {
		throw new RuntimeException( 'The passkey did not confirm that someone was there (user presence).' );
	}
	if ( ! ( $flags & 4 ) ) {
		throw new RuntimeException( 'The passkey did not check who you are (PIN, fingerprint or face). This manager requires that.' );
	}
	$count = unpack( 'N', substr( $bin, 33, 4 ) );
	return array( 'flags' => $flags, 'count' => (int) $count[1] );
}

function cpm_der( $tag, $content ) {
	$len = strlen( $content );
	if ( $len < 128 ) {
		return chr( $tag ) . chr( $len ) . $content;
	}
	$bytes = ltrim( pack( 'N', $len ), chr( 0 ) );
	return chr( $tag ) . chr( 128 | strlen( $bytes ) ) . $bytes . $content;
}

function cpm_der_int( $bin ) {
	$bin = ltrim( $bin, chr( 0 ) );
	if ( '' === $bin || ord( $bin[0] ) > 127 ) {
		$bin = chr( 0 ) . $bin;
	}
	return cpm_der( 2, $bin );
}

function cpm_pem( $der ) {
	return '-----BEGIN PUBLIC KEY-----' . chr( 10 ) . chunk_split( base64_encode( $der ), 64, chr( 10 ) ) . '-----END PUBLIC KEY-----' . chr( 10 );
}

/** Turn a COSE public key into what verification needs: array( alg, key ). */
function cpm_pk_cose_key( array $k ) {
	$kty = isset( $k[1] ) ? $k[1] : null;
	$alg = isset( $k[3] ) ? $k[3] : null;
	if ( 2 === $kty && -7 === $alg ) {
		if ( ( isset( $k[-1] ) ? $k[-1] : 0 ) !== 1 || ! isset( $k[-2], $k[-3] ) || 32 !== strlen( $k[-2] ) || 32 !== strlen( $k[-3] ) ) {
			throw new RuntimeException( 'The passkey has an elliptic-curve key this manager does not read (only P-256).' );
		}
		$der = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . chr( 4 ) . $k[-2] . $k[-3];
		$key = cpm_pem( $der );
	} elseif ( 3 === $kty && -257 === $alg ) {
		if ( ! isset( $k[-1], $k[-2] ) || strlen( $k[-1] ) < 256 ) {
			throw new RuntimeException( 'The passkey has an RSA key that is missing or shorter than 2048 bits.' );
		}
		$der = cpm_der( 48, cpm_der( 48, hex2bin( '06092a864886f70d0101010500' ) ) . cpm_der( 3, chr( 0 ) . cpm_der( 48, cpm_der_int( $k[-1] ) . cpm_der_int( $k[-2] ) ) ) );
		$key = cpm_pem( $der );
	} elseif ( 1 === $kty && -8 === $alg ) {
		if ( ( isset( $k[-1] ) ? $k[-1] : 0 ) !== 6 || ! isset( $k[-2] ) || 32 !== strlen( $k[-2] ) || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			throw new RuntimeException( 'The passkey has an Ed25519 key this manager can not check.' );
		}
		$key = base64_encode( $k[-2] );
	} else {
		throw new RuntimeException( 'The passkey uses a key type this manager does not support (' . var_export( $kty, true ) . '/' . var_export( $alg, true ) . ').' );
	}
	if ( -8 !== $alg && false === openssl_pkey_get_public( $key ) ) {
		throw new RuntimeException( "The passkey's public key could not be read." );
	}
	return array( $alg, $key );
}

function cpm_pk_verify( $alg, $key, $data, $sig ) {
	if ( -8 === (int) $alg ) {
		$pub = base64_decode( (string) $key );
		return 64 === strlen( $sig ) && function_exists( 'sodium_crypto_sign_verify_detached' ) && sodium_crypto_sign_verify_detached( $sig, $data, $pub );
	}
	return 1 === openssl_verify( $data, $sig, (string) $key, OPENSSL_ALGO_SHA256 );
}

/** Check a new passkey from navigator.credentials.create() and store it. Returns its name. */
function cpm_pk_register( array $in ) {
	$st = isset( $_SESSION['pk_reg'] ) ? $_SESSION['pk_reg'] : null;
	unset( $_SESSION['pk_reg'] );
	if ( ! $st || time() - $st['time'] > 300 ) {
		throw new RuntimeException( 'That took too long, or the page was reloaded. Click Add a passkey again.' );
	}
	if ( cpm_pk_rp_id() !== $st['rp'] ) {
		throw new RuntimeException( 'The page address changed while the passkey was being made.' );
	}
	cpm_pk_client_data( isset( $in['client'] ) ? $in['client'] : '', 'webauthn.create', $st['challenge'] );
	$pos = 0;
	$att = cpm_cbor( cpm_b64u_dec( isset( $in['attestation'] ) ? $in['attestation'] : '' ), $pos );
	if ( ! is_array( $att ) || ! isset( $att['authData'] ) || ! is_string( $att['authData'] ) ) {
		throw new RuntimeException( 'The passkey answer was garbled (attestation object).' );
	}
	$ad = $att['authData'];
	$a  = cpm_pk_auth_data( $ad, $st['rp'] );
	if ( ! ( $a['flags'] & 64 ) || strlen( $ad ) < 55 ) {
		throw new RuntimeException( 'The passkey answer had no new key in it.' );
	}
	$idlen = unpack( 'n', substr( $ad, 53, 2 ) );
	$idlen = (int) $idlen[1];
	if ( $idlen < 1 || $idlen > 1023 || strlen( $ad ) < 55 + $idlen + 1 ) {
		throw new RuntimeException( 'The passkey answer was garbled (credential id).' );
	}
	$cred_id = substr( $ad, 55, $idlen );
	$pos     = 55 + $idlen;
	$cose    = cpm_cbor( $ad, $pos );
	if ( ! is_array( $cose ) ) {
		throw new RuntimeException( 'The passkey answer was garbled (public key).' );
	}
	list( $alg, $key ) = cpm_pk_cose_key( $cose );
	if ( isset( $in['id'] ) && cpm_b64u( $cred_id ) !== (string) $in['id'] ) {
		throw new RuntimeException( 'The passkey answer was garbled (id mismatch).' );
	}

	$d  = cpm_pk_data();
	$id = cpm_b64u( $cred_id );
	if ( isset( $d['creds'][ $id ] ) ) {
		throw new RuntimeException( 'That passkey is already on the list.' );
	}
	if ( count( $d['creds'] ) >= 20 ) {
		throw new RuntimeException( 'The list already has 20 passkeys. Remove one first.' );
	}
	$name = trim( preg_replace( '/[^ -~]+/', '', (string) ( isset( $in['name'] ) ? $in['name'] : '' ) ) );
	$name = '' === $name ? 'Passkey ' . ( count( $d['creds'] ) + 1 ) : substr( $name, 0, 60 );
	$d['creds'][ $id ] = array(
		'name'    => $name,
		'rp'      => $st['rp'],
		'alg'     => $alg,
		'key'     => $key,
		'count'   => $a['count'],
		'created' => time(),
		'used'    => 0,
	);
	cpm_pk_save( $d );
	return $name;
}

/* ----------------------------------------------------------------------
 * Logging in with a passkey
 * -------------------------------------------------------------------- */

/** Options for navigator.credentials.get(), with a new challenge kept in the session. */
function cpm_pk_request_options() {
	$challenge          = random_bytes( 32 );
	$_SESSION['pk_get'] = array( 'challenge' => cpm_b64u( $challenge ), 'time' => time(), 'rp' => cpm_pk_rp_id() );
	return array(
		'challenge'        => cpm_b64u( $challenge ),
		'rpId'             => cpm_pk_rp_id(),
		'timeout'          => 120000,
		'userVerification' => 'required',
		'allowCredentials' => array(),
	);
}

/** Check an answer from navigator.credentials.get(). Returns the passkey's name. */
function cpm_pk_login( array $in ) {
	$st = isset( $_SESSION['pk_get'] ) ? $_SESSION['pk_get'] : null;
	unset( $_SESSION['pk_get'] );
	if ( ! $st || time() - $st['time'] > 300 ) {
		throw new RuntimeException( 'That took too long, or the page was reloaded. Try again.' );
	}
	$d  = cpm_pk_data();
	$id = isset( $in['id'] ) ? (string) $in['id'] : '';
	if ( '' === $id || ! isset( $d['creds'][ $id ] ) ) {
		throw new RuntimeException( "That passkey isn't on this manager's list. It may have been removed, or made for another manager." );
	}
	$c = $d['creds'][ $id ];
	if ( $c['rp'] !== $st['rp'] ) {
		throw new RuntimeException( 'That passkey belongs to ' . $c['rp'] . ', not ' . $st['rp'] . '.' );
	}
	if ( ! empty( $in['user'] ) && ! empty( $d['user'] ) && ! hash_equals( (string) $d['user'], (string) $in['user'] ) ) {
		throw new RuntimeException( 'That passkey was made for a different account.' );
	}
	$client = cpm_pk_client_data( isset( $in['client'] ) ? $in['client'] : '', 'webauthn.get', $st['challenge'] );
	$ad     = cpm_b64u_dec( isset( $in['auth'] ) ? $in['auth'] : '' );
	$a      = cpm_pk_auth_data( $ad, $st['rp'] );
	$sig    = cpm_b64u_dec( isset( $in['sig'] ) ? $in['sig'] : '' );
	if ( ! cpm_pk_verify( $c['alg'], $c['key'], $ad . hash( 'sha256', $client, true ), $sig ) ) {
		throw new RuntimeException( "The passkey's signature didn't check out." );
	}
	// A counter that goes backwards means the key may have been copied. Synced passkeys always send 0.
	if ( ( $a['count'] > 0 || $c['count'] > 0 ) && $a['count'] <= $c['count'] ) {
		throw new RuntimeException( "The passkey's use counter went backwards, which can mean it was copied. Remove it and add it again." );
	}
	$d['creds'][ $id ]['count'] = $a['count'];
	$d['creds'][ $id ]['used']  = time();
	cpm_pk_save( $d );
	return $c['name'];
}

/** Remove a passkey. Removing the last one turns password login back on. Returns its name. */
function cpm_pk_remove( $id ) {
	$d = cpm_pk_data();
	if ( ! isset( $d['creds'][ $id ] ) ) {
		throw new RuntimeException( 'That passkey is no longer on the list.' );
	}
	$name = $d['creds'][ $id ]['name'];
	unset( $d['creds'][ $id ] );
	if ( ! $d['creds'] ) {
		unset( $d['off'] );
	}
	cpm_pk_save( $d );
	return $name;
}

/** Browser-side helpers shared by the login page and the Login and passkeys page. */
function cpm_pk_js() {
	return <<<'JS'
var pkDec = function (s) {
	s = String(s).split('-').join('+').split('_').join('/');
	while (s.length % 4) { s += '='; }
	var r = atob(s), a = new Uint8Array(r.length);
	for (var i = 0; i < r.length; i++) { a[i] = r.charCodeAt(i); }
	return a.buffer;
};
var pkEnc = function (buf) {
	var a = new Uint8Array(buf), s = '';
	for (var i = 0; i < a.length; i++) { s += String.fromCharCode(a[i]); }
	return btoa(s).split('+').join('-').split('/').join('_').split('=').join('');
};
var pkWhy = function (e) {
	if (e && e.name === 'NotAllowedError') { return 'Cancelled, or the passkey prompt timed out.'; }
	if (e && e.name === 'InvalidStateError') { return 'This device already has a passkey for this manager.'; }
	if (e && e.name === 'SecurityError') { return 'The browser refused: this address can not use passkeys for the domain this manager asked for.'; }
	return String(e && e.message ? e.message : e);
};
JS;
}
