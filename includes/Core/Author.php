<?php
/**
 * Whose name new NitroSpark articles show.
 *
 * @package NitroSpark\Core
 */

namespace NitroSpark\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The author of new articles and of the images uploaded for them.
 *
 * Only the name on the article: every request still runs as the restricted
 * NitroSpark user (see ServiceUser), so its limits apply whoever is shown.
 *
 * Without a choice it is the administrator who connected the site. When that
 * user, or the chosen one, is gone or may no longer write posts, the article
 * shows NitroSpark, so publishing never fails because of the author.
 */
class Author {

	/** User id, or 0 for NitroSpark. Missing until an administrator chooses. */
	public const OPTION = 'nitrospark_author';

	/** Post meta on every article NitroSpark created, whoever its author is. */
	public const MARK = '_nitrospark';

	public const NITROSPARK = 0;

	/**
	 * The chosen author, or else the user who connected the site.
	 */
	private static function wanted(): int {
		return (int) get_option( self::OPTION, get_option( 'nitrospark_connected_by', self::NITROSPARK ) );
	}

	/**
	 * Whether this user can be shown as the author: may write posts on this
	 * site, and is not the NitroSpark user itself.
	 */
	private static function allowed( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'edit_posts' ) && ! ServiceUser::is_service_user( $user_id );
	}

	/**
	 * The author new articles get now: a user id, or 0 for NitroSpark.
	 */
	private static function current(): int {
		$wanted = self::wanted();
		return self::allowed( $wanted ) ? $wanted : self::NITROSPARK;
	}

	/**
	 * Names the author of a new article or image, unless the request does.
	 * Left out, WordPress uses the NitroSpark user the request runs as.
	 *
	 * With author_is_default the author in the request is only what our server
	 * suggests to plugins before 1.2.0, on sites that used a password before.
	 * Here the owner's setting decides, so it is dropped.
	 */
	public static function fill_in( \WP_REST_Request $request ): void {
		if ( isset( $request['author_is_default'] ) ) {
			if ( true === $request['author_is_default'] ) {
				unset( $request['author'] );
			}
			unset( $request['author_is_default'] );
		}

		$author = self::current();
		if ( $author && empty( $request['author'] ) && current_user_can( 'edit_others_posts' ) ) {
			$request->set_param( 'author', $author );
		}
	}

	/**
	 * Whether NitroSpark created this article. Articles from before 1.2.0 have
	 * no mark, but belong to the NitroSpark user.
	 */
	public static function is_nitrospark( \WP_Post $post ): bool {
		return get_post_meta( $post->ID, self::MARK, true ) || ServiceUser::is_service_user( (int) $post->post_author );
	}

	/**
	 * The name new articles will show if this user connects the site.
	 */
	public static function name_when_connected_by( int $user_id ): string {
		$author = (int) get_option( self::OPTION, $user_id );
		return self::allowed( $author ) ? get_userdata( $author )->display_name : 'NitroSpark';
	}

	/**
	 * What the setting shows.
	 *
	 * @return array{author:int,lost:bool,lost_name:string,users:array<int,array{id:int,name:string}>}
	 *         lost: the wanted author is gone or may no longer write posts.
	 */
	public static function setting(): array {
		$wanted = self::wanted();
		$lost   = $wanted > 0 && ! self::allowed( $wanted );
		$user   = $lost ? get_userdata( $wanted ) : false;

		return array(
			'author'    => self::current(),
			'lost'      => $lost,
			'lost_name' => $user ? $user->display_name : '',
			'users'     => self::users(),
		);
	}

	/**
	 * Saves the choice.
	 *
	 * @param mixed $author User id, or 0 for NitroSpark.
	 * @return true|\WP_Error
	 */
	public static function choose( $author ) {
		if ( ! rest_is_integer( $author ) || ( self::NITROSPARK !== (int) $author && ! self::allowed( (int) $author ) ) ) {
			return new \WP_Error( 'nitrospark_invalid_author', __( 'This user cannot write posts.', 'nitrospark' ), array( 'status' => 400 ) );
		}
		update_option( self::OPTION, (int) $author, false );
		return true;
	}

	/**
	 * Everyone who can be chosen, by name. A name that occurs twice gets the username added.
	 *
	 * @return array<int,array{id:int,name:string}>
	 */
	private static function users(): array {
		$query = array(
			'fields'  => array( 'ID', 'display_name', 'user_login' ),
			'orderby' => array( 'display_name' => 'ASC', 'user_login' => 'ASC' ),
		);
		$users = get_users( $query + array( 'capability' => 'edit_posts', 'exclude' => array( (int) get_option( ServiceUser::OPTION, 0 ) ) ) );

		// A network administrator may write here without having a role on this site.
		$current = self::current();
		if ( $current && ! in_array( $current, array_map( 'intval', wp_list_pluck( $users, 'ID' ) ), true ) ) {
			$users = array_merge( get_users( $query + array( 'include' => array( $current ), 'blog_id' => 0 ) ), $users );
		}

		$times = array_count_values( array_merge( array( 'NitroSpark' ), wp_list_pluck( $users, 'display_name' ) ) );
		return array_map(
			static fn( $user ) => array(
				'id'   => (int) $user->ID,
				'name' => $times[ $user->display_name ] > 1 ? "{$user->display_name} ({$user->user_login})" : $user->display_name,
			),
			$users
		);
	}
}
