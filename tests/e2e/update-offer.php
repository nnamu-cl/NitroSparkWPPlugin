<?php
/**
 * Test only, copied to mu-plugins by upgrade.py: offers the packaged version
 * as an update, so WordPress runs its real "Update now" code on it.
 */
add_filter(
	'site_transient_update_plugins',
	static function ( $updates ) {
		$updates           = is_object( $updates ) ? $updates : new stdClass();
		$updates->response = (array) ( $updates->response ?? array() );

		$updates->response['nitrospark/nitrospark.php'] = (object) array(
			'slug'        => 'nitrospark',
			'plugin'      => 'nitrospark/nitrospark.php',
			'new_version' => '99.0', // Higher than any release, so it is always offered.
			'package'     => '/package/nitrospark.zip',
		);
		return $updates;
	}
);
