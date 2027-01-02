<?php
/**
 * Config file for the NitroSpark plugin.
 *
 * @package NitroSpark
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(

	/*
	|--------------------------------------------------------------------------
	| NitroSpark App URL
	|--------------------------------------------------------------------------
	|
	| For local development against another NitroSpark instance, define
	| NITROSPARK_APP_URL in wp-config.php instead of editing this file.
	|
	*/

	'nitrospark_url' => 'https://app.nitrospark.ai',

	/*
	|--------------------------------------------------------------------------
	| NitroSpark API URL
	|--------------------------------------------------------------------------
	|
	| Where a connected site sends its visitor events (Insights\Sender).
	| NITROSPARK_API_URL in wp-config.php replaces it.
	|
	*/

	'nitrospark_api_url' => 'https://backendserver.nitrospark.ai',
);
