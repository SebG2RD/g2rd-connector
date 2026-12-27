<?php
/**
 * Arbre de substitution, étape 3 : le dossier `uploads` d'un site e-commerce courant (des images : l'original
 * et six tailles dérivées, plus quelques gros fichiers). Octets aléatoires (incompressibles, comme des JPEG),
 * tirage déterministe. Écrit seulement dans /arbre/site/wp-content/uploads. Garde : le marqueur de l'arbre.
 *
 * Usage : php fabriquer-uploads.php [originaux=8300] [gros=40]
 */
declare(strict_types=1);

if ( ! is_file( '/arbre/ARBRE_DE_SUBSTITUTION' ) ) {
	fwrite( STDERR, "Refus : ce n'est pas l'arbre de substitution.\n" );
	exit( 2 );
}
$originals = (int) ( $argv[1] ?? 8300 );
$large     = (int) ( $argv[2] ?? 40 );
mt_srand( 20261227 );
$pool = random_bytes( 32 * 1024 * 1024 );
$root = '/arbre/site/wp-content/uploads';
// Parts de l'original pour les six tailles dérivées (150, 300, 768, 1024, 1536, 2048 px).
$ratios = [ 0.02, 0.05, 0.12, 0.18, 0.28, 0.40 ];

$write = static function ( string $path, int $size ) use ( $pool ): void {
	$offset = mt_rand( 0, strlen( $pool ) - $size - 1 > 0 ? strlen( $pool ) - 1 - min( $size, strlen( $pool ) - 1 ) : 0 );
	$head   = hash( 'sha256', $path, true ) . $path . "\n"; // l'en-tête rend chaque fichier distinct.
	$h      = fopen( $path, 'xb' );
	fwrite( $h, $head );
	$left = $size - strlen( $head );
	while ( $left > 0 ) {
		$chunk = min( $left, strlen( $pool ) - $offset );
		fwrite( $h, substr( $pool, $offset, $chunk ) );
		$left  -= $chunk;
		$offset = 0;
	}
	fclose( $h );
};

$count = 0;
for ( $i = 0; $i < $originals; $i++ ) {
	$year  = 2019 + intdiv( $i * 8, $originals );
	$month = sprintf( '%02d', 1 + ( $i % 12 ) );
	$dir   = "$root/$year/$month";
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0755, true );
	}
	// Taille lognormale autour de 300 Kio, bornée 30 Kio - 1,5 Mio.
	$u    = max( 1e-9, mt_rand() / mt_getrandmax() );
	$v    = mt_rand() / mt_getrandmax();
	$norm = sqrt( -2 * log( $u ) ) * cos( 2 * M_PI * $v );
	$size = (int) max( 30000, min( 1500000, 300000 * exp( 0.7 * $norm ) ) );
	$name = sprintf( 'photo-%05d', $i );
	$write( "$dir/$name.jpg", $size );
	++$count;
	foreach ( $ratios as $k => $r ) {
		$write( "$dir/$name-$k.jpg", max( 2000, (int) ( $size * $r ) ) );
		++$count;
	}
}
$dir = "$root/documents";
mkdir( $dir, 0755, true );
for ( $i = 0; $i < $large; $i++ ) {
	$write( sprintf( '%s/piece-%02d.%s', $dir, $i, 0 === $i % 3 ? 'mp4' : ( 1 === $i % 3 ? 'pdf' : 'zip' ) ), ( 20 + mt_rand( 0, 70 ) ) * 1024 * 1024 );
	++$count;
}
echo "uploads: $count fichiers\n";
