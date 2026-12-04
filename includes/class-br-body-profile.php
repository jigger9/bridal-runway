<?php
/**
 * Turns a bride's measurements into a dress size, a body shape and a prompt for the AI.
 *
 * Pure PHP with no WordPress calls, so it can be unit tested on its own.
 * The AI cannot follow centimetres exactly; it follows a size and a shape. That is why the
 * measurements are reduced to these two values here, and the same values feed the size guide.
 */
class BR_Body_Profile {

	/**
	 * Generic EU women's size chart in cm: size => [bust, waist, hips].
	 * Replace with the supplier's own chart once Hadassa sends it (filter `br_size_chart`).
	 */
	public const DEFAULT_CHART = array(
		34 => array( 80, 64, 88 ),
		36 => array( 84, 68, 92 ),
		38 => array( 88, 72, 96 ),
		40 => array( 92, 76, 100 ),
		42 => array( 96, 80, 104 ),
		44 => array( 100, 84, 108 ),
		46 => array( 104, 88, 112 ),
		48 => array( 110, 94, 118 ),
		50 => array( 116, 100, 124 ),
		52 => array( 122, 106, 130 ),
	);

	public const LIMITS = array(
		'height' => array( 135, 200 ),
		'bust'   => array( 65, 160 ),
		'waist'  => array( 50, 150 ),
		'hips'   => array( 70, 170 ),
	);

	public float $height;
	public float $bust;
	public float $waist;
	public float $hips;

	/** @var array<int, array{0: float|int, 1: float|int, 2: float|int}> */
	private array $chart;

	/**
	 * @param array<string, mixed> $m Keys: height, bust, waist, hips (cm).
	 * @param array<int, array>|null $chart Size chart, defaults to DEFAULT_CHART.
	 * @throws InvalidArgumentException When a value is missing or out of range.
	 */
	public function __construct( array $m, ?array $chart = null ) {
		foreach ( self::LIMITS as $key => $range ) {
			if ( ! isset( $m[ $key ] ) || ! is_numeric( $m[ $key ] ) ) {
				throw new InvalidArgumentException( "missing_$key" );
			}
			$value = (float) $m[ $key ];
			if ( $value < $range[0] || $value > $range[1] ) {
				throw new InvalidArgumentException( "out_of_range_$key" );
			}
			$this->$key = $value;
		}
		$this->chart = $chart ?? self::DEFAULT_CHART;
		ksort( $this->chart );
	}

	/**
	 * Smallest size that fits all three measurements. For a fitted dress the largest
	 * measurement decides, and the seamstress takes in the rest.
	 * Returns null when the bride is larger than the chart (we then suggest a video call).
	 */
	public function size(): ?int {
		foreach ( $this->chart as $size => $max ) {
			if ( $this->bust <= $max[0] && $this->waist <= $max[1] && $this->hips <= $max[2] ) {
				return (int) $size;
			}
		}
		return null;
	}

	/**
	 * Which measurement forces the size up. Shown to the bride ("your size is set by your hips"),
	 * and tells the shop which part of the dress will need altering.
	 */
	public function deciding_measurement(): ?string {
		$size = $this->size();
		if ( null === $size ) {
			return null;
		}
		$keys = array_keys( $this->chart );
		$idx  = array_search( $size, $keys, true );
		if ( 0 === $idx ) {
			return null;
		}
		$prev = $this->chart[ $keys[ $idx - 1 ] ];
		$over = array(
			'bust'  => $this->bust - $prev[0],
			'waist' => $this->waist - $prev[1],
			'hips'  => $this->hips - $prev[2],
		);
		arsort( $over );
		return (string) array_key_first( $over );
	}

	/** One of: hourglass, pear, inverted_triangle, apple, rectangle. */
	public function shape(): string {
		$b = $this->bust;
		$w = $this->waist;
		$h = $this->hips;

		if ( $w >= 0.9 * $b && $w >= 0.9 * $h ) {
			return 'apple';
		}
		if ( $h - $b > 0.05 * $b ) {
			return 'pear';
		}
		if ( $b - $h > 0.05 * $h ) {
			return 'inverted_triangle';
		}
		if ( $w <= 0.75 * min( $b, $h ) ) {
			return 'hourglass';
		}
		return 'rectangle';
	}

	public function height_class(): string {
		if ( $this->height < 160 ) {
			return 'petite';
		}
		if ( $this->height > 172 ) {
			return 'tall';
		}
		return 'average height';
	}

	/** English prompt for the image model that builds the bride's body. */
	public function prompt(): string {
		$shapes = array(
			'hourglass'         => 'an hourglass figure with a defined waist',
			'pear'              => 'a pear-shaped figure with fuller hips than bust',
			'inverted_triangle' => 'an inverted-triangle figure with a fuller bust than hips',
			'apple'             => 'an apple-shaped figure with a fuller midsection',
			'rectangle'         => 'a straight, rectangular figure with little waist definition',
		);

		$size      = $this->size();
		$size_text = null === $size ? sprintf( 'a plus-size body above EU size %d', (int) array_key_last( $this->chart ) ) : sprintf( 'a body that wears EU dress size %d', $size );

		return sprintf(
			'Full-body photo of the same woman as in the face reference, %s (%d cm tall), with %s and %s. ' .
			'Standing upright facing the camera, arms relaxed at her sides, wearing a plain fitted white slip and simple nude high heels, ' .
			'She stands at the far end of a long glossy white wedding runway, the runway stretching towards the camera, soft warm stage lights, ' .
			'white flowers and blurred guests along both sides, elegant fashion show atmosphere, photorealistic, whole body visible from head to feet.',
			$this->height_class(),
			(int) round( $this->height ),
			$size_text,
			$shapes[ $this->shape() ]
		);
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		return array(
			'height'   => $this->height,
			'bust'     => $this->bust,
			'waist'    => $this->waist,
			'hips'     => $this->hips,
			'size'     => $this->size(),
			'shape'    => $this->shape(),
			'deciding' => $this->deciding_measurement(),
		);
	}
}
