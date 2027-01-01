<?php
/*
 * Rules for buffers with co-sedimenting components, which us_mpi_analysis can
 * only simulate with ASTFVM.
 */

/**
 * Why this buffer compressibility cannot be submitted, or '' when it can.
 * null and an empty value mean 0.
 *
 * @param mixed $compress  the buffer's compressibility
 * @param bool  $has_cosed the buffer has co-sedimenting components
 */
function cosed_validate_compress( $compress, bool $has_cosed ): string
{
  if ( $compress === null  ||  ( is_string( $compress )  &&  trim( $compress ) === '' ) )
    return '';

  if ( ! is_numeric( $compress )  ||  ! is_finite( (float)$compress ) )
    return 'The buffer compressibility is not a finite number. Correct the buffer before submitting.';

  if ( $has_cosed  &&  abs( (float)$compress ) > 0.0 )
    return 'A buffer with co-sedimenting components cannot also be compressible. ' .
           'Set the buffer compressibility to 0.';

  return '';
}

/**
 * How messages name a dataset: its number, file and buffer, as far as known.
 *
 * @param mixed $dataset_id  the dataset's position in the job, from 0
 */
function cosed_dataset_label( $dataset_id, array $dataset ): string
{
  $names = array();

  if ( ! empty( $dataset['auc'] ) )
    $names[] = $dataset['auc'];

  if ( ! empty( $dataset['buffer_description'] ) )
    $names[] = 'buffer "' . $dataset['buffer_description'] . '"';

  return 'Dataset ' . ( (int)$dataset_id + 1 ) . ( $names ? ' (' . implode( ', ', $names ) . ')' : '' );
}

/**
 * The number us_mpi_analysis would read from this value, which it trims and
 * requires to be finite; null when it would refuse it.
 *
 * @param mixed $value
 */
function cosed_number( $value ): ?float
{
  $text = trim( (string)$value );

  if ( ! is_numeric( $text )  ||  ! is_finite( (float)$text ) )
    return null;

  return (float)$text;
}

/**
 * Whether us_mpi_analysis puts a component with this overlay value in the upper
 * layer (us_mpi_jobconfig.cpp, flag_attr).
 *
 * @param mixed $overlay
 */
function cosed_is_overlaying( $overlay ): bool
{
  $text = trim( (string)$overlay );

  return $text === 'T'  ||  strcasecmp( $text, 'true' ) === 0  ||
         ( preg_match( '/^[+-]?\d+$/', $text ) === 1  &&  (int)$text !== 0 );
}

/**
 * Why us_mpi_analysis would refuse these component records, or '' when it reads
 * them (us_mpi_jobconfig.cpp, read_cosed_component and its later checks).
 */
function cosed_validate_components( array $cosedcomponents ): string
{
  $names = array(); // Names seen, by layer
  $guids = array(); // GUID => name

  foreach ( $cosedcomponents as $component )
  {
    $name     = (string)( $component['name'] ?? '' );
    $label    = trim( $name ) === '' ? 'Component <unnamed>' : 'Component "' . trim( $name ) . '"';
    $problems = array();

    if ( trim( $name ) === '' )
      $problems[] = 'the name is missing';

    // Field => whether a negative value is refused
    foreach ( array( 'conc' => true, 's' => false, 'D' => true, 'vbar' => false ) as $field => $signed )
    {
      $number = cosed_number( $component[$field] ?? '' );

      if ( $number === null )
        $problems[] = "$field is missing or not a finite number";
      else if ( $signed  &&  $number < 0.0 )
        $problems[] = "$field must not be negative";
    }

    foreach ( array( 'dens' => 'density', 'visc' => 'viscosity' ) as $field => $what )
    {
      $values = preg_split( '/\s+/', (string)( $component[$field] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );

      if ( count( $values ) !== 6  ||  in_array( null, array_map( 'cosed_number', $values ), true ) )
        $problems[] = "the $what coefficients must be 6 finite numbers";
    }

    if ( ! empty( $problems ) )
      return $label . ': ' . implode( '; ', $problems ) . '. Correct the buffer before submitting.';

    // The same name may be in both layers, but only once in each
    $layer = cosed_is_overlaying( $component['overlay'] ?? '0' ) ? 'upper' : 'lower';

    if ( isset( $names[$layer][$name] ) )
      return "$label is listed more than once in the $layer layer. Correct the buffer before submitting.";

    $names[$layer][$name] = true;

    $guid = (string)( $component['guid'] ?? '' );

    if ( $guid === '' )
      continue;

    if ( isset( $guids[$guid] )  &&  $guids[$guid] !== $name )
      return "$label shares its GUID with component \"{$guids[$guid]}\". Correct the buffer before submitting.";

    $guids[$guid] = $name;
  }

  return '';
}

/**
 * Why these datasets cannot be submitted with this method, or '' when they can.
 * Every dataset is checked.
 *
 * @param mixed $method   the payload's method
 * @param array $datasets the payload's datasets
 */
function cosed_submission_refusal( $method, array $datasets ): string
{
  $is_ga = preg_match( '/^(GA|DMGA)([_-]|$)/i', (string)$method ) === 1;

  foreach ( $datasets as $dataset_id => $ds )
  {
    $where  = cosed_dataset_label( $dataset_id, $ds ) . ': ';
    $cosed  = $ds['cosedcomponents'] ?? array();
    $reason = cosed_validate_compress( $ds['compress'] ?? null, ! empty( $cosed ) );

    if ( $reason !== '' )
      return $where . $reason;

    if ( empty( $cosed ) )
      continue;

    if ( $is_ga )
      return $where . 'GA and DMGA analyses do not support buffers with co-sedimenting components. ' .
             'Use a 2DSA or PCSA analysis.';

    $reason = cosed_validate_components( $cosed );

    if ( $reason !== '' )
      return $where . $reason;

    if ( count( $ds['speedsteps'] ?? array() ) > 1 )
    { // Multi-speed data allows only components that diffuse without sedimenting
      foreach ( $cosed as $component )
      {
        if ( abs( cosed_number( $component['s'] ) ) > 0.0 )
          return $where . 'multi-speed data cannot be analyzed with a buffer component that sediments ' .
                 '(s must be 0).';
      }
    }
  }

  return '';
}

/**
 * The grids to submit a dataset with: ASTFVM with the moving (ASTFEM) time grid
 * when its buffer has co-sedimenting components, else the ones asked for.
 *
 * @param array $cosedcomponents the dataset's co-sedimenting components
 * @param mixed $radial_grid     the posted radial grid
 * @param mixed $time_grid       the posted time grid
 */
function cosed_effective_grids( array $cosedcomponents, $radial_grid, $time_grid ): array
{
  if ( ! empty( $cosedcomponents ) )
    return array( 'radial_grid' => 4, 'time_grid' => 1 );

  return array( 'radial_grid' => $radial_grid, 'time_grid' => $time_grid );
}

/**
 * What a submission form says before the job is submitted: why datasets will be
 * refused, or which datasets will not run with the selected grids. '' when the
 * selected settings apply to every dataset.
 *
 * @param mixed $method   the analysis method
 * @param array $datasets each dataset's database values, as for a submission
 */
function cosed_grid_notice( $method, array $datasets ): string
{
  $refused  = array();
  $affected = array();

  foreach ( $datasets as $dataset_id => $ds )
  {
    $reason = cosed_submission_refusal( $method, array( $dataset_id => $ds ) );

    if ( $reason !== '' )
    {
      $refused[] = $reason;
      continue;
    }

    $grids = cosed_effective_grids( $ds['cosedcomponents'] ?? array(), 'selected', 'selected' );

    if ( $grids['radial_grid'] === 'selected' )
      continue;

    // The labels of radial_grid_input() and time_grid_input()
    $radial = array( 4 => 'ASTFVM' )[$grids['radial_grid']];
    $time   = array( 1 => 'Moving (listed as ASTFEM)' )[$grids['time_grid']];

    $affected[] = cosed_dataset_label( $dataset_id, $ds ) .
                  ": Radial Grid $radial, Time Grid $time, whatever is selected.";
  }

  if ( ! empty( $refused ) )
  {
    $title = 'This job cannot be submitted:';
    $lines = $refused;
  }
  else if ( ! empty( $affected ) )
  {
    $title = 'Co-sedimenting buffer components override the selected grid settings:';
    $lines = $affected;

    if ( count( $affected ) < count( $datasets ) )
      $lines[] = 'All other datasets keep the selected settings.';
  }
  else
    return '';

  $escaped = array_map( function( $line ) { return htmlspecialchars( $line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }, $lines );

  return "<p class='message'><b>$title</b><br />\n" . implode( "<br />\n", $escaped ) . "</p>\n";
}
