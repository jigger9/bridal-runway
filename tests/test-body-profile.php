<?php
/**
 * Tests for BR_Body_Profile. Run: php tests/test-body-profile.php
 * (No WordPress needed: the class is pure PHP.)
 */
require __DIR__ . '/../includes/class-br-body-profile.php';

$failures = 0;
function check( string $name, $expected, $actual ): void {
	global $failures;
	if ( $expected === $actual ) {
		echo "ok   $name\n";
		return;
	}
	$failures++;
	echo "FAIL $name: expected " . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . "\n";
}

$p = fn( $h, $b, $w, $hi ) => new BR_Body_Profile( array( 'height' => $h, 'bust' => $b, 'waist' => $w, 'hips' => $hi ) );

// Size: the largest measurement decides.
check( 'exact size 38', 38, $p( 165, 88, 72, 96 )->size() );
check( 'hips push to 42', 42, $p( 165, 88, 72, 103 )->size() );
check( 'hips decide', 'hips', $p( 165, 88, 72, 103 )->deciding_measurement() );
check( 'bust pushes to 44', 44, $p( 170, 99, 76, 100 )->size() );
check( 'bust decides', 'bust', $p( 170, 99, 76, 100 )->deciding_measurement() );
check( 'smallest size has no decider', null, $p( 160, 78, 60, 85 )->deciding_measurement() );
check( 'above chart -> null', null, $p( 165, 130, 110, 135 )->size() );

// Shapes.
check( 'hourglass', 'hourglass', $p( 165, 92, 68, 94 )->shape() );
check( 'pear', 'pear', $p( 165, 86, 70, 102 )->shape() );
check( 'inverted triangle', 'inverted_triangle', $p( 165, 100, 78, 92 )->shape() );
check( 'apple', 'apple', $p( 165, 100, 95, 100 )->shape() );
check( 'rectangle', 'rectangle', $p( 165, 90, 76, 92 )->shape() );

// Height classes and prompt.
check( 'petite', 'petite', $p( 155, 88, 72, 96 )->height_class() );
check( 'tall', 'tall', $p( 178, 88, 72, 96 )->height_class() );
$prompt = $p( 165, 86, 70, 102 )->prompt();
check( 'prompt has size', true, str_contains( $prompt, 'EU dress size 42' ) );
check( 'prompt has shape', true, str_contains( $prompt, 'pear-shaped' ) );
check( 'prompt has height', true, str_contains( $prompt, '165 cm' ) );
check( 'plus-size prompt', true, str_contains( $p( 165, 130, 110, 135 )->prompt(), 'above EU size 52' ) );

// Custom supplier chart.
$chart = array( 1 => array( 90, 74, 98 ), 2 => array( 96, 80, 104 ) );
check( 'custom chart', 2, ( new BR_Body_Profile( array( 'height' => 165, 'bust' => 91, 'waist' => 70, 'hips' => 95 ), $chart ) )->size() );

// Validation.
foreach ( array( array( 'height' => 120, 'bust' => 88, 'waist' => 72, 'hips' => 96 ), array( 'height' => 165, 'bust' => 88, 'hips' => 96 ), array( 'height' => 'abc', 'bust' => 88, 'waist' => 72, 'hips' => 96 ) ) as $i => $bad ) {
	try {
		new BR_Body_Profile( $bad );
		check( "rejects bad input $i", true, false );
	} catch ( InvalidArgumentException $e ) {
		check( "rejects bad input $i", true, true );
	}
}

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
