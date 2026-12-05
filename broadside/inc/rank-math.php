<?php
/**
 * Rank Math integration for Digest news sites.
 *
 * Broadside defers article JSON-LD to Rank Math when RANK_MATH_VERSION is defined.
 * These hooks make that delegation actually match a journal of record: NewsArticle
 * (not generic Article), podcast VideoObject on the same URL as the player, and
 * canonical enforcement for legacy short permalinks.
 *
 * @package Broadside
 * @since   1.4.6
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

/**
 * Default Rank Math article schema type for editorial posts.
 *
 * @since 1.4.6
 * @param string $type      Current article type.
 * @param string $post_type Post type slug.
 * @return string
 */
function shadow_digest_rank_math_default_article_type( string $type, string $post_type ): string {
	if ( 'post' === $post_type ) {
		return 'NewsArticle';
	}

	return $type;
}
add_filter( 'rank_math/settings/snippet/article_type', 'shadow_digest_rank_math_default_article_type', 10, 2 );

/**
 * Whether a schema node type is Article (or an array containing it).
 *
 * @since 1.4.6
 * @param mixed $type @type value from JSON-LD.
 * @return bool
 */
function shadow_digest_schema_node_is_article( $type ): bool {
	if ( 'Article' === $type ) {
		return true;
	}

	return is_array( $type ) && in_array( 'Article', $type, true );
}

/**
 * Upgrade Article nodes in Rank Math's graph to NewsArticle and attach VideoObject when present.
 *
 * @since 1.4.6
 * @param array<string, mixed> $data   Rank Math JSON-LD payload.
 * @param mixed                $jsonld Rank Math JsonLD instance (unused).
 * @return array<string, mixed>
 */
if ( ! function_exists( 'shadow_digest_rank_math_json_ld' ) ) :
function shadow_digest_rank_math_json_ld( array $data, $jsonld ): array {
	// Rank Math may run this filter before the global $post is set; fall back to the
	// queried object ID that the main query (or Rank Math) already resolved.
	$post = get_post();
	if ( ! $post instanceof WP_Post ) {
		$queried = get_queried_object();
		if ( $queried instanceof WP_Post ) {
			$post = $queried;
		} else {
			$queried_id = (int) get_queried_object_id();
			if ( $queried_id > 0 ) {
				$post = get_post( $queried_id );
			}
		}
	}
	$permalink  = ( $post instanceof WP_Post ) ? (string) get_permalink( $post ) : '';
	$uses_graph = isset( $data['@graph'] ) && is_array( $data['@graph'] );
	$article_id = '';
	$targets    = $uses_graph ? $data['@graph'] : $data;

	if ( ! is_array( $targets ) || empty( $targets ) ) {
		return $data;
	}

	foreach ( $targets as $key => $node ) {
		if ( ! is_array( $node ) ) {
			continue;
		}

		// Rank Math Free sometimes emits an empty string (or empty array) @type on
		// the rich-snippet entity while still filling headline/dates.
		$type_raw   = $node['@type'] ?? '';
		$type_empty = ( '' === $type_raw || null === $type_raw || false === $type_raw
			|| ( is_array( $type_raw ) && array() === $type_raw ) );
		$looks_like_article = ! empty( $node['headline'] ) || ! empty( $node['datePublished'] )
			|| ( is_string( $key ) && in_array( $key, array( 'richSnippet', 'NewsArticle', 'Article', 'blogPosting' ), true ) );
		$is_article = shadow_digest_schema_node_is_article( $type_raw )
			|| 'NewsArticle' === $type_raw
			|| ( $type_empty && $looks_like_article );

		if ( $is_article ) {
			$targets[ $key ]['@type'] = 'NewsArticle';
			$article_id               = (string) ( $node['@id'] ?? ( '' !== $permalink ? $permalink . '#article' : '' ) );
		}
	}

	if ( $uses_graph ) {
		$data['@graph'] = $targets;
	} else {
		$data = $targets;
	}

	// Identity enrichment runs on every view (homepage included). Episode media
	// nodes stay post-only further below.
	$audio_url = '';
	$iso_dur   = '';
	if ( $post instanceof WP_Post && 'post' === $post->post_type ) {
		if ( '' === $permalink ) {
			$permalink = (string) get_permalink( $post );
		}
		$audio_url = (string) get_post_meta( $post->ID, SHADOW_DIGEST_PODCAST_META_URL, true );
		$duration  = (string) get_post_meta( $post->ID, SHADOW_DIGEST_PODCAST_META_DURATION, true );
		$iso_dur   = ( '' !== $duration && preg_match( '/^\d+:\d{2}(:\d{2})?$/', $duration ) )
			? shadow_digest_podcast_duration_to_iso8601( $duration )
			: '';
	}

	if ( $post instanceof WP_Post && 'post' === $post->post_type && '' !== $audio_url && wp_http_validate_url( $audio_url ) ) {
		$audio_id   = $permalink . '#episode-audio';
		$audio_node = array(
			'@type'       => 'AudioObject',
			'@id'         => $audio_id,
			'name'        => shadow_digest_plain_text( get_the_title( $post ) ),
			'description' => shadow_digest_plain_text( get_the_excerpt( $post ) ),
			'uploadDate'  => (string) get_the_date( DATE_W3C, $post ),
			'contentUrl'  => esc_url_raw( $audio_url ),
			'encodingFormat' => 'audio/mpeg',
			'inLanguage'  => get_bloginfo( 'language' ),
		);
		if ( '' !== $iso_dur ) {
			$audio_node['duration'] = $iso_dur;
		}

		if ( $uses_graph ) {
			$data['@graph'][] = $audio_node;
			$link_targets     = &$data['@graph'];
		} else {
			$data['digest-episode-audio'] = $audio_node;
			$link_targets                 = &$data;
		}

		if ( '' !== $article_id ) {
			foreach ( $link_targets as $index => $node ) {
				if ( ! is_array( $node ) ) {
					continue;
				}
				if ( ( $node['@id'] ?? '' ) === $article_id || 'NewsArticle' === ( $node['@type'] ?? '' ) ) {
					$link_targets[ $index ]['audio'] = array( '@id' => $audio_id );
					break;
				}
			}
		}
	}

	$show_video = ( $post instanceof WP_Post && 'post' === $post->post_type )
		? (bool) shadow_digest_get( 'shadow_digest_podcast_show_video' )
		: false;
	$video_url  = ( $show_video && $post instanceof WP_Post )
		? (string) get_post_meta( $post->ID, SHADOW_DIGEST_PODCAST_META_VIDEO_URL, true )
		: '';
	if ( '' !== $video_url && wp_http_validate_url( $video_url ) ) {
		$video_id   = $permalink . '#episode-video';
		$video_node = array(
			'@type'       => 'VideoObject',
			'@id'         => $video_id,
			'name'        => shadow_digest_plain_text( get_the_title( $post ) ),
			'description' => shadow_digest_plain_text( get_the_excerpt( $post ) ),
			'uploadDate'  => (string) get_the_date( DATE_W3C, $post ),
			'contentUrl'  => esc_url_raw( $video_url ),
			'embedUrl'    => $permalink,
			'inLanguage'  => get_bloginfo( 'language' ),
		);

		if ( has_post_thumbnail( $post ) ) {
			$image = wp_get_attachment_image_src( (int) get_post_thumbnail_id( $post ), 'full' );
			if ( is_array( $image ) ) {
				$video_node['thumbnailUrl'] = $image[0];
			}
		}

		if ( '' !== $iso_dur ) {
			$video_node['duration'] = $iso_dur;
		}

		if ( $uses_graph ) {
			$data['@graph'][] = $video_node;
			$link_targets     = &$data['@graph'];
		} else {
			$data['digest-episode-video'] = $video_node;
			$link_targets                 = &$data;
		}

		if ( '' !== $article_id ) {
			foreach ( $link_targets as $index => $node ) {
				if ( ! is_array( $node ) ) {
					continue;
				}
				if ( ( $node['@id'] ?? '' ) === $article_id || 'NewsArticle' === ( $node['@type'] ?? '' ) ) {
					$link_targets[ $index ]['video'] = array( '@id' => $video_id );
					break;
				}
			}
		}
	}

	// Publisher + WebSite identity for AI citation / Google publisher signals.
	// Rank Math often emits a bare Organization name; we fill the rest from
	// theme mods + Rank Math titles options without inventing a second graph.
	$home_url = home_url( '/' );
	$org_id   = untrailingslashit( $home_url ) . '/#organization';
	$site_id  = untrailingslashit( $home_url ) . '/#website';
	$series_id = untrailingslashit( $home_url ) . '/#podcast';

	$site_name = shadow_digest_plain_text( get_bloginfo( 'name', 'display' ) );
	$rm_titles = get_option( 'rank-math-options-titles', array() );
	$rm_titles = is_array( $rm_titles ) ? $rm_titles : array();

	$org_desc = '';
	if ( ! empty( $rm_titles['organization_description'] ) && is_string( $rm_titles['organization_description'] ) ) {
		$org_desc = shadow_digest_plain_text( $rm_titles['organization_description'] );
	}
	if ( '' === $org_desc ) {
		$home_desc = isset( $rm_titles['homepage_description'] ) ? (string) $rm_titles['homepage_description'] : '';
		$org_desc  = shadow_digest_plain_text( $home_desc );
	}

	$alternate = '';
	if ( ! empty( $rm_titles['website_alternate_name'] ) && is_string( $rm_titles['website_alternate_name'] ) ) {
		$alternate = shadow_digest_plain_text( $rm_titles['website_alternate_name'] );
	}
	if ( '' === $alternate ) {
		$alternate = 'The Infamous';
	}

	$strapline = function_exists( 'shadow_digest_get' )
		? shadow_digest_plain_text( (string) shadow_digest_get( 'shadow_digest_strapline' ) )
		: '';

	$legal   = function_exists( 'shadow_digest_publisher_legal' ) ? shadow_digest_publisher_legal() : '';
	$founded = function_exists( 'shadow_digest_founded' ) ? shadow_digest_founded() : '';

	$same_as = array();
	foreach ( array( 'social_url_youtube', 'social_url_facebook', 'social_url_twitter', 'social_url_instagram', 'social_url_linkedin' ) as $social_key ) {
		if ( ! empty( $rm_titles[ $social_key ] ) && is_string( $rm_titles[ $social_key ] ) && wp_http_validate_url( $rm_titles[ $social_key ] ) ) {
			$same_as[] = esc_url_raw( $rm_titles[ $social_key ] );
		}
	}
	if ( function_exists( 'shadow_digest_get' ) ) {
		$pod_dir = (string) shadow_digest_get( 'shadow_digest_podcast_directory_url' );
		if ( '' !== $pod_dir && wp_http_validate_url( $pod_dir ) ) {
			$same_as[] = esc_url_raw( $pod_dir );
		}
		$yt = (string) shadow_digest_get( 'shadow_digest_youtube_url' );
		if ( '' !== $yt && wp_http_validate_url( $yt ) ) {
			$same_as[] = esc_url_raw( $yt );
		}
	}
	$same_as = array_values( array_unique( $same_as ) );

	$logo_url = '';
	if ( ! empty( $rm_titles['knowledgegraph_logo'] ) && is_string( $rm_titles['knowledgegraph_logo'] ) ) {
		$logo_url = esc_url_raw( $rm_titles['knowledgegraph_logo'] );
	}
	if ( '' === $logo_url && function_exists( 'shadow_digest_get' ) ) {
		$pod_img = (string) shadow_digest_get( 'shadow_digest_podcast_image' );
		if ( '' !== $pod_img && wp_http_validate_url( $pod_img ) ) {
			$logo_url = esc_url_raw( $pod_img );
		}
	}
	if ( '' === $logo_url ) {
		$icon_id = (int) get_option( 'site_icon' );
		if ( $icon_id > 0 ) {
			$icon = wp_get_attachment_image_url( $icon_id, 'full' );
			if ( is_string( $icon ) && '' !== $icon ) {
				$logo_url = esc_url_raw( $icon );
			}
		}
	}

	$targets = isset( $data['@graph'] ) && is_array( $data['@graph'] ) ? $data['@graph'] : $data;
	if ( ! is_array( $targets ) ) {
		return $data;
	}

	$has_org    = false;
	$has_series = false;
	foreach ( $targets as $key => $node ) {
		if ( ! is_array( $node ) ) {
			continue;
		}

		$type = $node['@type'] ?? '';
		$types = is_array( $type ) ? $type : array( $type );

		if ( array_intersect( $types, array( 'Organization', 'NewsMediaOrganization', 'Publisher' ) ) ) {
			$has_org = true;
			$targets[ $key ]['@type'] = 'NewsMediaOrganization';
			$targets[ $key ]['@id']   = $node['@id'] ?? $org_id;
			$targets[ $key ]['name']  = $site_name;
			$targets[ $key ]['url']   = untrailingslashit( $home_url );
			if ( '' !== $alternate ) {
				$targets[ $key ]['alternateName'] = $alternate;
			}
			if ( '' !== $org_desc ) {
				$targets[ $key ]['description'] = $org_desc;
			}
			if ( '' !== $strapline ) {
				$targets[ $key ]['slogan'] = $strapline;
			}
			if ( '' !== $legal ) {
				$targets[ $key ]['legalName'] = $legal;
			}
			if ( $founded ) {
				$targets[ $key ]['foundingDate'] = (string) $founded;
			}
			if ( '' !== $logo_url ) {
				$targets[ $key ]['logo'] = array(
					'@type' => 'ImageObject',
					'@id'   => untrailingslashit( $home_url ) . '/#logo',
					'url'   => $logo_url,
				);
				$targets[ $key ]['image'] = array( '@id' => untrailingslashit( $home_url ) . '/#logo' );
			}
			if ( ! empty( $same_as ) ) {
				$targets[ $key ]['sameAs'] = $same_as;
			}
			$targets[ $key ]['publishingPrinciples'] = untrailingslashit( $home_url ) . '/';
			$targets[ $key ]['brand'] = array(
				'@type' => 'Brand',
				'name'  => $alternate,
			);
		}

		if ( in_array( 'WebSite', $types, true ) ) {
			$targets[ $key ]['@id']  = $node['@id'] ?? $site_id;
			$targets[ $key ]['name'] = $site_name;
			$targets[ $key ]['url']  = untrailingslashit( $home_url );
			if ( '' !== $alternate ) {
				$targets[ $key ]['alternateName'] = $alternate;
			}
			if ( '' !== $org_desc ) {
				$targets[ $key ]['description'] = $org_desc;
			}
			$targets[ $key ]['publisher'] = array( '@id' => $org_id );
			$targets[ $key ]['inLanguage'] = $node['inLanguage'] ?? get_bloginfo( 'language' );
		}

		if ( array_intersect( $types, array( 'WebPage', 'CollectionPage' ) ) ) {
			if ( '' !== $org_desc && empty( $node['description'] ) ) {
				$targets[ $key ]['description'] = $org_desc;
			}
			if ( ! empty( $node['name'] ) && is_string( $node['name'] ) ) {
				// Rank Math sometimes HTML-entities the CollectionPage name (&amp;).
				$decoded = html_entity_decode( $node['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$decoded = html_entity_decode( $decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$targets[ $key ]['name'] = shadow_digest_plain_text( $decoded );
			}
		}

		if ( in_array( 'PodcastSeries', $types, true ) ) {
			$has_series = true;
		}

		$node_type  = $targets[ $key ]['@type'] ?? ( $node['@type'] ?? '' );
		$type_empty = ( '' === $node_type || null === $node_type || false === $node_type
			|| ( is_array( $node_type ) && array() === $node_type ) );
		$looks_like_article = ! empty( $node['headline'] ) || ! empty( $node['datePublished'] )
			|| ( is_string( $key ) && in_array( $key, array( 'richSnippet', 'NewsArticle', 'Article', 'blogPosting' ), true ) );
		$is_news = ( 'NewsArticle' === $node_type )
			|| shadow_digest_schema_node_is_article( $node_type )
			|| ( $type_empty && $looks_like_article );
		if ( $is_news ) {
			$targets[ $key ]['@type'] = 'NewsArticle';
			if ( empty( $targets[ $key ]['publisher'] ) ) {
				$targets[ $key ]['publisher'] = array( '@id' => $org_id );
			}
			if ( empty( $targets[ $key ]['isPartOf'] ) ) {
				$targets[ $key ]['isPartOf'] = array( '@id' => $site_id );
			}
			if ( empty( $targets[ $key ]['inLanguage'] ) ) {
				$targets[ $key ]['inLanguage'] = get_bloginfo( 'language' );
			}
			// Prefer Rank Math SEO description / OG when the graph still has a raw excerpt.
			$seo_desc = '';
			if ( $post instanceof WP_Post ) {
				$seo_desc = (string) get_post_meta( $post->ID, 'rank_math_description', true );
				if ( '' === $seo_desc ) {
					$seo_desc = (string) get_post_meta( $post->ID, 'rank_math_facebook_description', true );
				}
			}
			if ( '' !== $seo_desc ) {
				$targets[ $key ]['description'] = shadow_digest_plain_text( $seo_desc );
			}
		}
	}

	if ( ! $has_org ) {
		$org_node = array(
			'@type' => 'NewsMediaOrganization',
			'@id'   => $org_id,
			'name'  => $site_name,
			'url'   => untrailingslashit( $home_url ),
		);
		if ( '' !== $alternate ) {
			$org_node['alternateName'] = $alternate;
		}
		if ( '' !== $org_desc ) {
			$org_node['description'] = $org_desc;
		}
		$targets['publisher'] = $org_node;
	}

	// PodcastSeries on the homepage + PodcastEpisode on audio posts.
	$podcast_on = function_exists( 'shadow_digest_get' ) && (bool) shadow_digest_get( 'shadow_digest_podcast_enable' );
	if ( $podcast_on && ! $has_series && ( is_front_page() || is_home() || ( $post instanceof WP_Post && '' !== $audio_url ) ) ) {
		$series_name = function_exists( 'shadow_digest_get' ) ? (string) shadow_digest_get( 'shadow_digest_podcast_title' ) : $site_name;
		$series_sum  = function_exists( 'shadow_digest_get' ) ? (string) shadow_digest_get( 'shadow_digest_podcast_summary' ) : $org_desc;
		$series_name = shadow_digest_plain_text( '' !== $series_name ? $series_name : $site_name );
		$series_sum  = shadow_digest_plain_text( '' !== $series_sum ? $series_sum : $org_desc );

		$series = array(
			'@type'       => 'PodcastSeries',
			'@id'         => $series_id,
			'name'        => $series_name,
			'url'         => home_url( '/feed/podcast/' ),
			'description' => $series_sum,
			'inLanguage'  => get_bloginfo( 'language' ),
			'webFeed'     => home_url( '/feed/podcast/' ),
			'publisher'   => array( '@id' => $org_id ),
		);
		if ( '' !== $logo_url ) {
			$series['image'] = $logo_url;
		}
		// Named key — Rank Math's entity map is associative; numeric pushes break it.
		$targets['digestPodcastSeries'] = $series;
		$has_series = true;
	}

	if ( $podcast_on && $post instanceof WP_Post && '' !== $audio_url && wp_http_validate_url( $audio_url ) ) {
		$episode = array(
			'@type'        => 'PodcastEpisode',
			'@id'          => $permalink . '#podcast-episode',
			'url'          => $permalink,
			'name'         => shadow_digest_plain_text( get_the_title( $post ) ),
			'description'  => shadow_digest_plain_text( get_the_excerpt( $post ) ),
			'datePublished'=> (string) get_the_date( DATE_W3C, $post ),
			'inLanguage'   => get_bloginfo( 'language' ),
			'isPartOf'     => array( '@id' => $series_id ),
			'associatedMedia' => array(
				'@type'          => 'MediaObject',
				'contentUrl'     => esc_url_raw( $audio_url ),
				'encodingFormat' => 'audio/mpeg',
			),
		);
		if ( '' !== $iso_dur ) {
			$episode['duration'] = $iso_dur;
		}
		if ( has_post_thumbnail( $post ) ) {
			$image = wp_get_attachment_image_src( (int) get_post_thumbnail_id( $post ), 'full' );
			if ( is_array( $image ) ) {
				$episode['image'] = $image[0];
			}
		}
		$targets['digestPodcastEpisode'] = $episode;
	}

	if ( $uses_graph ) {
		$data['@graph'] = array_values( $targets );
	} else {
		// Keep Rank Math's associative entity map (publisher, website, richSnippet…).
		$data = $targets;
	}

	return $data;
}
add_filter( 'rank_math/json_ld', 'shadow_digest_rank_math_json_ld', 999, 2 );
endif;

/**
 * Convert podcast duration (mm:ss or hh:mm:ss) to ISO-8601 duration for VideoObject.
 *
 * @since 1.4.6
 * @param string $duration Human duration from post meta.
 * @return string ISO-8601 duration or empty string when unparsable.
 */
function shadow_digest_podcast_duration_to_iso8601( string $duration ): string {
	$parts = array_map( 'intval', explode( ':', $duration ) );
	$count = count( $parts );

	if ( 2 === $count ) {
		return sprintf( 'PT%dM%dS', $parts[0], $parts[1] );
	}

	if ( 3 === $count ) {
		return sprintf( 'PT%dH%dM%dS', $parts[0], $parts[1], $parts[2] );
	}

	return '';
}

/**
 * Redirect requests that hit a bare post slug to the dated canonical permalink.
 *
 * WordPress usually canonical-redirects when it knows the post, but rank-math +
 * migration history left some short URLs indexed separately; a hard 301 to
 * get_permalink() keeps one URL form in GSC.
 *
 * @since 1.4.6
 * @return void
 */
function shadow_digest_enforce_dated_permalink_redirect(): void {
	if ( is_admin() || ! is_singular( 'post' ) ) {
		return;
	}

	$post = get_queried_object();
	if ( ! $post instanceof WP_Post ) {
		return;
	}

	$canonical = (string) get_permalink( $post );
	$requested = shadow_digest_requested_url();

	if ( '' === $requested || '' === $canonical ) {
		return;
	}

	$canonical_path = (string) wp_parse_url( $canonical, PHP_URL_PATH );
	$requested_path = (string) wp_parse_url( $requested, PHP_URL_PATH );

	if ( '' === $canonical_path || '' === $requested_path ) {
		return;
	}

	if ( untrailingslashit( $canonical_path ) !== untrailingslashit( $requested_path ) ) {
		wp_safe_redirect( $canonical, 301 );
		exit;
	}
}
add_action( 'template_redirect', 'shadow_digest_enforce_dated_permalink_redirect', 1 );

/**
 * The front-end URL the visitor requested (scheme + host + path).
 *
 * @since 1.4.6
 * @return string
 */
function shadow_digest_requested_url(): string {
	if ( empty( $_SERVER['HTTP_HOST'] ) ) {
		return '';
	}

	$scheme = is_ssl() ? 'https' : 'http';
	$path   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
	$path   = (string) wp_parse_url( $path, PHP_URL_PATH );

	return $scheme . '://' . sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) . $path;
}
