<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Who is allowed to look at the numbers.
 *
 * The dashboard has always been gated on `view_vireo_analytics` rather than on
 * being an administrator, which was the right shape, but only administrators
 * ever got the capability and nothing could hand it out. In practice that
 * meant showing a client or an editor their own traffic required making them
 * an administrator, which is a considerably larger grant than "can read a
 * chart".
 *
 * Reading analytics is separate from changing how analytics works. Settings,
 * imports and anything destructive stay on `manage_options`; this only ever
 * grants the read.
 *
 * A second, narrower capability lets someone read the numbers for the posts
 * they wrote and nothing else, so a multi-author site can show each author
 * their own traffic without handing them the whole site's. Holding both
 * means holding the wider one.
 */
final class Roles {

	public const CAPABILITY = 'view_vireo_analytics';

	public const OWN_CAPABILITY = 'view_own_vireo_analytics';

	/** Administrators always have it and it is never taken away from them. */
	public const ALWAYS = 'administrator';

	/**
	 * Roles a site owner can grant this to, as slug => display name.
	 *
	 * @return array<string,string>
	 */
	public static function assignable(): array {
		$roles = wp_roles()->get_names();
		unset( $roles[ self::ALWAYS ] );

		return array_map( 'translate_user_role', $roles );
	}

	/**
	 * Role slugs that currently hold the capability, administrators aside.
	 *
	 * Read from the roles themselves rather than from a stored setting, so a
	 * capability granted by another plugin or by WP-CLI shows up here honestly
	 * instead of the screen claiming otherwise.
	 *
	 * @return string[]
	 */
	public static function with_access(): array {
		$out = [];

		foreach ( array_keys( self::assignable() ) as $slug ) {
			$role = get_role( $slug );
			if ( $role && $role->has_cap( self::CAPABILITY ) ) {
				$out[] = $slug;
			}
		}

		return $out;
	}

	/**
	 * Role slugs that hold the own-posts capability.
	 *
	 * @return string[]
	 */
	public static function with_own_access(): array {
		$out = [];

		foreach ( array_keys( self::assignable() ) as $slug ) {
			$role = get_role( $slug );
			if ( $role && $role->has_cap( self::OWN_CAPABILITY ) ) {
				$out[] = $slug;
			}
		}

		return $out;
	}

	/**
	 * The user whose posts the current viewer is limited to, or 0 when the
	 * viewer is not limited: either they can read everything, or they can
	 * read nothing at all. Every query that serves an own-posts viewer reads
	 * its scope from here, so the rule lives in one place. Callers check
	 * class_exists() first, as Settings does: several of them are also loaded
	 * on their own, and without this class nobody holds a limited scope.
	 */
	public static function author_scope(): int {
		if ( current_user_can( self::CAPABILITY ) || ! current_user_can( self::OWN_CAPABILITY ) ) {
			return 0;
		}

		return (int) get_current_user_id();
	}

	/**
	 * Make the granted set exactly $slugs. Roles not listed lose it.
	 *
	 * @param string[] $slugs
	 */
	public static function apply( array $slugs ): void {
		self::sync( self::CAPABILITY, $slugs );

		// Whatever else happened, administrators keep it. Removing it from
		// themselves would lock the last person out of their own dashboard.
		$admin = get_role( self::ALWAYS );
		if ( $admin && ! $admin->has_cap( self::CAPABILITY ) ) {
			$admin->add_cap( self::CAPABILITY );
		}
	}

	/**
	 * Make the set of roles limited to their own posts exactly $slugs.
	 * Administrators already read everything, so they are never in it.
	 *
	 * @param string[] $slugs
	 */
	public static function apply_own( array $slugs ): void {
		self::sync( self::OWN_CAPABILITY, $slugs );
	}

	/**
	 * @param string[] $slugs
	 */
	private static function sync( string $cap, array $slugs ): void {
		$valid = array_keys( self::assignable() );
		$want  = array_values( array_intersect( $slugs, $valid ) );

		foreach ( $valid as $slug ) {
			$role = get_role( $slug );
			if ( ! $role ) {
				continue;
			}

			$should_have = in_array( $slug, $want, true );
			$has         = $role->has_cap( $cap );

			// add_cap() and remove_cap() both write an option, so only touch a
			// role that is actually changing.
			if ( $should_have && ! $has ) {
				$role->add_cap( $cap );
			} elseif ( ! $should_have && $has ) {
				$role->remove_cap( $cap );
			}
		}
	}
}
