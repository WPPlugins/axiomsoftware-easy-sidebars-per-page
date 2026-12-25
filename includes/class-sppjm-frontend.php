<?php
/**
 * Front-end output.
 *
 * The plugin never edits theme files. It hooks into the same WordPress
 * functions every classic theme already uses to print a sidebar
 * (is_active_sidebar() and dynamic_sidebar()), so it works with any theme
 * that registers widget areas:
 *
 * - "replace": the widget area's widgets are emptied for this page and the
 *   page's blocks are printed in their place.
 * - "before" / "after": the blocks are printed around the normal widgets.
 * - "hide": the widget area reports itself as empty, so the theme skips it.
 *
 * Each block is wrapped in the theme's own widget markup (before_widget,
 * before_title, ...) so it picks up the theme's sidebar styling.
 *
 * @package SidebarsPerPage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end rendering.
 */
class SPPJM_Frontend {

	/**
	 * Per-request plan: widget area id => [ side, mode, post ].
	 *
	 * @var array|null
	 */
	private static $plan = null;

	/**
	 * Rendered output cache, so blocks run once per request.
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * Recursion guard for the shortcode.
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Extra attributes for script files taken from block HTML: handle => [ name => value ].
	 *
	 * @var array
	 */
	private static $script_attrs = array();

	/**
	 * Hook in.
	 */
	public static function init() {
		add_filter( 'sidebars_widgets', array( __CLASS__, 'filter_sidebars_widgets' ), 20 );
		add_filter( 'is_active_sidebar', array( __CLASS__, 'filter_is_active' ), 20, 2 );
		add_filter( 'dynamic_sidebar_has_widgets', array( __CLASS__, 'filter_has_widgets' ), 20, 2 );
		add_action( 'dynamic_sidebar_before', array( __CLASS__, 'before_sidebar' ), 10, 1 );
		add_action( 'dynamic_sidebar_after', array( __CLASS__, 'after_sidebar' ), 10, 1 );
		add_shortcode( 'sppjm_sidebar', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * The post whose sidebar applies to this request, or 0.
	 *
	 * @return int
	 */
	private static function current_post_id() {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! did_action( 'wp' ) ) {
			return 0;
		}
		$types = SPPJM_Settings::post_types();
		$id    = ( ! empty( $types ) && is_singular( $types ) ) ? (int) get_queried_object_id() : 0;

		/**
		 * Filters which post's sidebar applies to this request (0 = none). The WooCommerce
		 * support uses it so the Shop page's own sidebar shows on the shop.
		 *
		 * @param int $id Post ID, or 0.
		 */
		return (int) apply_filters( 'sppjm_current_post_id', $id );
	}

	/**
	 * The sidebar data for a request: the page's own blocks, or whatever an
	 * add-on supplies (a reusable sidebar, a sitewide rule, an archive).
	 *
	 * @param int $post_id Post ID, or 0 when the request is not a single post.
	 * @return array|null Normalized data, or null when nothing applies.
	 */
	private static function data_for( $post_id ) {
		$key = 'data|' . (int) $post_id;
		if ( array_key_exists( $key, self::$cache ) ) {
			return self::$cache[ $key ];
		}
		$data = $post_id ? SPPJM_Sidebars::get_page_data( $post_id ) : null;

		/**
		 * Filters the sidebar data used for a request.
		 *
		 * @param array|null $data    Normalized data, or null when nothing applies.
		 * @param int        $post_id Post ID, or 0 for archives, search, 404 and the like.
		 */
		$data = apply_filters( 'sppjm_request_data', $data, (int) $post_id );
		$data = is_array( $data ) ? SPPJM_Sidebars::normalize( $data ) : null;

		self::$cache[ $key ] = $data;
		return $data;
	}

	/**
	 * Work out, once per request, which widget areas this page changes.
	 *
	 * @return array
	 */
	private static function plan() {
		if ( null !== self::$plan ) {
			return self::$plan;
		}
		if ( ! did_action( 'wp' ) ) {
			return array(); // Too early to know the page; don't cache.
		}

		self::$plan = array();
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return self::$plan;
		}
		$post_id = self::current_post_id();
		$data    = self::data_for( $post_id );
		if ( null === $data ) {
			return self::$plan;
		}
		$mapping = SPPJM_Sidebars::get_mapping();

		foreach ( SPPJM_Sidebars::SIDES as $side ) {
			if ( 'widget' !== $mapping[ $side ]['status'] ) {
				continue;
			}
			$mode       = $data[ $side ]['mode'];
			$has_blocks = ! empty( $data[ $side ]['blocks'] );

			// No blocks and not hidden = leave the theme alone.
			if ( 'hide' !== $mode && ! $has_blocks ) {
				continue;
			}

			self::$plan[ $mapping[ $side ]['id'] ] = array(
				'side' => $side,
				'mode' => $mode,
				'post' => $post_id,
			);
		}

		return self::$plan;
	}

	/**
	 * Look up the plan entry for a sidebar index.
	 *
	 * @param int|string $index Sidebar index as passed by core.
	 * @return array|null
	 */
	private static function entry( $index ) {
		$plan = self::plan();
		if ( empty( $plan ) ) {
			return null;
		}
		$index = is_int( $index ) ? 'sidebar-' . $index : (string) $index;
		if ( isset( $plan[ $index ] ) ) {
			return $plan[ $index ];
		}
		foreach ( $plan as $id => $entry ) {
			if ( sanitize_title( $id ) === $index ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Empty the widgets of replaced or hidden widget areas.
	 *
	 * @param array $sidebars_widgets Widget area id => widget ids.
	 * @return array
	 */
	public static function filter_sidebars_widgets( $sidebars_widgets ) {
		if ( ! is_array( $sidebars_widgets ) ) {
			return $sidebars_widgets;
		}
		foreach ( self::plan() as $id => $entry ) {
			if ( 'replace' === $entry['mode'] || 'hide' === $entry['mode'] ) {
				$sidebars_widgets[ $id ] = array();
			}
		}
		return $sidebars_widgets;
	}

	/**
	 * Tell the theme whether the widget area has content.
	 *
	 * @param bool       $is_active Core's answer.
	 * @param int|string $index     Sidebar index.
	 * @return bool
	 */
	public static function filter_is_active( $is_active, $index ) {
		$entry = self::entry( $index );
		if ( ! $entry ) {
			return $is_active;
		}
		return 'hide' !== $entry['mode'];
	}

	/**
	 * Report widgets present so themes don't print fallback content.
	 *
	 * @param bool       $has   Core's answer.
	 * @param int|string $index Sidebar index.
	 * @return bool
	 */
	public static function filter_has_widgets( $has, $index ) {
		$entry = self::entry( $index );
		if ( ! $entry || 'hide' === $entry['mode'] ) {
			return $has;
		}
		return true;
	}

	/**
	 * Print blocks at the start of a widget area.
	 *
	 * @param int|string $index Sidebar id.
	 */
	public static function before_sidebar( $index ) {
		$entry = self::entry( $index );
		if ( $entry && in_array( $entry['mode'], array( 'replace', 'before' ), true ) ) {
			echo wp_kses( self::render_side( $entry['post'], $entry['side'], (string) $index ), self::allowed_html() );
		}
	}

	/**
	 * Print blocks at the end of a widget area.
	 *
	 * @param int|string $index Sidebar id.
	 */
	public static function after_sidebar( $index ) {
		$entry = self::entry( $index );
		if ( $entry && 'after' === $entry['mode'] ) {
			echo wp_kses( self::render_side( $entry['post'], $entry['side'], (string) $index ), self::allowed_html() );
		}
	}

	/**
	 * Widget wrapper markup for a widget area.
	 *
	 * @param string $sidebar_id Widget area id, or '' for manual placement.
	 * @param string $side       left|right.
	 * @return array
	 */
	public static function wrapper_args( $sidebar_id, $side ) {
		global $wp_registered_sidebars;

		$args = array(
			'before_widget' => '<section id="%1$s" class="widget %2$s">',
			'after_widget'  => '</section>',
			'before_title'  => '<h2 class="widget-title">',
			'after_title'   => '</h2>',
		);

		if ( '' !== $sidebar_id && isset( $wp_registered_sidebars[ $sidebar_id ] ) ) {
			foreach ( array_keys( $args ) as $key ) {
				if ( isset( $wp_registered_sidebars[ $sidebar_id ][ $key ] ) ) {
					$args[ $key ] = (string) $wp_registered_sidebars[ $sidebar_id ][ $key ];
				}
			}
		}

		return (array) apply_filters( 'sppjm_wrapper_args', $args, $side, $sidebar_id );
	}

	/**
	 * Render a page's blocks for one side.
	 *
	 * @param int    $post_id    Post ID.
	 * @param string $side       left|right.
	 * @param string $sidebar_id Widget area id, or '' for manual placement.
	 * @return string
	 */
	public static function render_side( $post_id, $side, $sidebar_id = '' ) {
		$key = $post_id . '|' . $side . '|' . $sidebar_id;
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		if ( self::$depth > 0 ) {
			return ''; // A block is trying to render a sidebar inside a sidebar.
		}

		$data = self::data_for( $post_id );
		if ( null === $data ) {
			return '';
		}
		$out = self::render_list( $data[ $side ]['blocks'], $side, $post_id, $sidebar_id, self::layers( $data ) );
		$out = (string) apply_filters( 'sppjm_sidebar_output', $out, $side, $post_id, $sidebar_id );

		self::$cache[ $key ] = $out;
		return $out;
	}

	/**
	 * The page designs that apply to a sidebar's data, lowest first.
	 *
	 * @param array $data Normalized sidebar data.
	 * @return array[]
	 */
	public static function layers( $data ) {
		if ( isset( $data['design_layers'] ) && is_array( $data['design_layers'] ) ) {
			return $data['design_layers'];
		}
		return isset( $data['design'] ) && is_array( $data['design'] ) ? array( $data['design'] ) : array();
	}

	/**
	 * Render a list of blocks in a widget area's markup, with the design applied.
	 * Pro uses this for library sidebars in other widget areas and product page spots.
	 *
	 * @param array  $blocks     Blocks.
	 * @param string $side       left|right.
	 * @param int    $post_id    Post ID (0 outside single posts).
	 * @param string $sidebar_id Widget area id, or '' for manual placement.
	 * @param array  $layers     Page designs, lowest first (laid over the sitewide design).
	 * @param string $id_prefix  Prefix for the block ids.
	 * @return string
	 */
	public static function render_list( $blocks, $side, $post_id, $sidebar_id = '', $layers = array(), $id_prefix = '' ) {
		if ( self::$depth > 0 ) {
			return '';
		}
		++self::$depth;

		$args   = self::wrapper_args( $sidebar_id, $side );
		$prefix = '' !== $id_prefix ? $id_prefix : 'sppjm-' . $side;
		$base   = SPPJM_Style::merge( ...array_values( (array) $layers ) );
		$scope  = SPPJM_Style::scope( $base );
		$out    = '';

		foreach ( (array) $blocks as $i => $block ) {
			/**
			 * Filters whether a block is shown. Add-ons use this for display rules.
			 *
			 * @param bool   $visible Whether to show the block.
			 * @param array  $block   Block data.
			 * @param string $side    left|right.
			 * @param int    $post_id Post ID (0 outside single posts).
			 */
			if ( ! apply_filters( 'sppjm_block_visible', true, $block, $side, $post_id ) ) {
				continue;
			}
			$inner = self::move_assets( self::render_block( $block, $post_id ) );
			if ( '' === trim( $inner ) ) {
				continue;
			}

			/**
			 * A block's own design (Pro), laid over the sidebar's design.
			 *
			 * @param array $design Partial design (empty = none).
			 * @param array $block  Block data.
			 */
			$own = (array) apply_filters( 'sppjm_block_design', array(), $block );
			$bs  = $own ? SPPJM_Style::scope( SPPJM_Style::merge( ...array_merge( array_values( (array) $layers ), array( $own ) ) ) ) : $scope;

			$id     = $prefix . '-' . ( $i + 1 );
			$class  = 'sppjm-block sppjm-block-' . $block['type'];
			$before = $args['before_widget'];
			$placed = false;
			if ( false !== strpos( $before, '%' ) ) {
				try {
					$before = sprintf( $before, $id, trim( $class . ' ' . $bs['class'] ) );
					$placed = true;
				} catch ( \Throwable $e ) {
					$before = $args['before_widget'];
				}
			}
			if ( ! $placed ) {
				$before = SPPJM_Style::add_class( $before, $class . ' ' . $bs['class'] );
			}

			$title = '';
			if ( '' !== $block['title'] ) {
				$bt    = trim( $args['before_title'] );
				$title = '' === $bt
					? '<h2 class="sppjm-title">' . esc_html( $block['title'] ) . '</h2>'
					: SPPJM_Style::add_class( $args['before_title'], 'sppjm-title' ) . esc_html( $block['title'] ) . $args['after_title'];
			}

			SPPJM_Style::add_scope_css( $bs );
			$out .= $before . $title . $inner . $args['after_widget'];
		}

		--self::$depth;
		return $out;
	}

	/**
	 * Render one block.
	 *
	 * @param array $block Block data.
	 * @return string
	 */
	public static function render_block( $block, $post_id = 0 ) {
		switch ( $block['type'] ) {
			case 'shortcode':
			case 'html':
				return do_shortcode( $block['content'] );

			case 'menu':
				if ( ! $block['menu'] || ! is_nav_menu( $block['menu'] ) ) {
					return '';
				}
				$menu = wp_nav_menu(
					apply_filters(
						'sppjm_nav_menu_args',
						array(
							'menu'            => (int) $block['menu'],
							'container'       => 'nav',
							'container_class' => 'sppjm-menu',
							'fallback_cb'     => false,
							'echo'            => false,
						),
						$block
					)
				);
				return $menu ? $menu : '';

		}

		/**
		 * Renders block types added by add-ons.
		 *
		 * @param string $html    Output (empty by default).
		 * @param array  $block   Block data.
		 * @param int    $post_id Post ID (0 outside single posts).
		 */
		return (string) apply_filters( 'sppjm_render_block', '', $block, $post_id );
	}

	/**
	 * Escape sidebar HTML for output.
	 *
	 * Everything a sidebar prints goes through wp_kses() with the tags allowed in post
	 * content, plus the form, iframe, svg and ad (<ins>) tags that shortcodes and menus
	 * commonly print. <style> and <script> never reach this point: move_assets() hands
	 * them to WordPress with wp_add_inline_style(), wp_enqueue_script() and
	 * wp_add_inline_script() first.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function kses( $html ) {
		return wp_kses( (string) $html, self::allowed_html() );
	}

	/**
	 * Tags and attributes allowed in sidebar output.
	 *
	 * @return array
	 */
	public static function allowed_html() {
		static $allowed = null;
		if ( null !== $allowed ) {
			return $allowed;
		}
		$global = array(
			'class'            => true,
			'id'               => true,
			'style'            => true,
			'title'            => true,
			'role'             => true,
			'hidden'           => true,
			'tabindex'         => true,
			'aria-label'       => true,
			'aria-hidden'      => true,
			'aria-labelledby'  => true,
			'aria-describedby' => true,
			'aria-expanded'    => true,
			'aria-controls'    => true,
			'aria-current'     => true,
			'data-*'           => true,
		);
		$extra = array(
			'form'     => array( 'action' => true, 'method' => true, 'name' => true, 'target' => true, 'enctype' => true, 'autocomplete' => true, 'novalidate' => true ),
			'input'    => array( 'type' => true, 'name' => true, 'value' => true, 'placeholder' => true, 'checked' => true, 'disabled' => true, 'readonly' => true, 'required' => true, 'min' => true, 'max' => true, 'step' => true, 'size' => true, 'maxlength' => true, 'pattern' => true, 'autocomplete' => true, 'list' => true, 'multiple' => true, 'accept' => true ),
			'select'   => array( 'name' => true, 'multiple' => true, 'disabled' => true, 'required' => true, 'size' => true, 'autocomplete' => true ),
			'option'   => array( 'value' => true, 'selected' => true, 'disabled' => true, 'label' => true ),
			'optgroup' => array( 'label' => true, 'disabled' => true ),
			'textarea' => array( 'name' => true, 'rows' => true, 'cols' => true, 'placeholder' => true, 'disabled' => true, 'readonly' => true, 'required' => true, 'maxlength' => true ),
			'button'   => array( 'type' => true, 'name' => true, 'value' => true, 'disabled' => true ),
			'label'    => array( 'for' => true ),
			'fieldset' => array( 'disabled' => true, 'name' => true ),
			'legend'   => array(),
			'datalist' => array(),
			'output'   => array( 'for' => true, 'name' => true ),
			'iframe'   => array( 'src' => true, 'width' => true, 'height' => true, 'frameborder' => true, 'allow' => true, 'allowfullscreen' => true, 'loading' => true, 'referrerpolicy' => true, 'sandbox' => true, 'name' => true, 'scrolling' => true ),
			'ins'      => array( 'datetime' => true, 'cite' => true ),
			'noscript' => array(),
			'picture'  => array(),
			'source'   => array( 'src' => true, 'srcset' => true, 'sizes' => true, 'type' => true, 'media' => true, 'width' => true, 'height' => true ),
			'svg'      => array( 'xmlns' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'focusable' => true, 'preserveaspectratio' => true ),
			'g'        => array( 'fill' => true, 'stroke' => true, 'transform' => true ),
			'path'     => array( 'd' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'fill-rule' => true, 'clip-rule' => true, 'transform' => true ),
			'circle'   => array( 'cx' => true, 'cy' => true, 'r' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true ),
			'rect'     => array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true, 'fill' => true, 'stroke' => true ),
			'line'     => array( 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'stroke' => true, 'stroke-width' => true ),
			'polyline' => array( 'points' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true ),
			'polygon'  => array( 'points' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true ),
			'title'    => array(),
			'use'      => array( 'href' => true, 'xlink:href' => true ),
		);
		$allowed = wp_kses_allowed_html( 'post' );
		foreach ( $extra as $tag => $attrs ) {
			$allowed[ $tag ] = array_merge( isset( $allowed[ $tag ] ) ? (array) $allowed[ $tag ] : array(), $global, $attrs );
		}

		/**
		 * Filters the tags and attributes allowed in sidebar output (passed to wp_kses()).
		 *
		 * @param array $allowed Allowed tags => attributes.
		 */
		$allowed = (array) apply_filters( 'sppjm_allowed_html', $allowed );
		return $allowed;
	}

	/**
	 * Take <style> and <script> out of a block's HTML and give them to WordPress:
	 * CSS through wp_add_inline_style(), script files through wp_enqueue_script()
	 * and inline JavaScript through wp_add_inline_script(), all printed in the footer
	 * (or the head, when the sidebar is built before it). Scripts can only be in a
	 * block when it was saved by a user with the unfiltered_html capability, or when
	 * a shortcode from another plugin or the theme printed them.
	 *
	 * @param string $html Block HTML.
	 * @return string The HTML without <style> and <script>.
	 */
	public static function move_assets( $html ) {
		$html = (string) $html;
		if ( false === stripos( $html, '<style' ) && false === stripos( $html, '<script' ) ) {
			return $html;
		}

		// CSS.
		$html = preg_replace_callback(
			'#<style\b[^>]*>(.*?)</style\s*>#is',
			function ( $m ) {
				SPPJM_Style::add_inline_css( 'b' . substr( md5( $m[1] ), 0, 10 ), $m[1] );
				return '';
			},
			$html
		);

		// JavaScript, in order: files are enqueued, inline code is added after them.
		$deps = array();
		$html = preg_replace_callback(
			'#<script\b([^>]*)>(.*?)</script\s*>#is',
			function ( $m ) use ( &$deps ) {
				$attrs = array();
				foreach ( (array) wp_kses_hair( $m[1], wp_allowed_protocols() ) as $name => $attr ) {
					$attrs[ strtolower( $name ) ] = isset( $attr['value'] ) ? (string) $attr['value'] : '';
				}
				$type = isset( $attrs['type'] ) ? strtolower( trim( $attrs['type'] ) ) : '';
				if ( '' !== $type && ! in_array( $type, array( 'text/javascript', 'application/javascript', 'module' ), true ) ) {
					return ''; // Not JavaScript (JSON data, templates): not printed.
				}

				$src = isset( $attrs['src'] ) ? esc_url_raw( $attrs['src'] ) : '';
				if ( '' !== $src ) {
					$handle = 'sppjm-js-' . substr( md5( $src ), 0, 12 );
					if ( ! wp_script_is( $handle, 'registered' ) ) {
						$args = array( 'in_footer' => true );
						if ( isset( $attrs['async'] ) ) {
							$args['strategy'] = 'async';
						} elseif ( isset( $attrs['defer'] ) ) {
							$args['strategy'] = 'defer';
						}
						// No version: the address is someone else's file, used exactly as written.
						wp_register_script( $handle, $src, array(), null, $args ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
						$keep = array();
						foreach ( $attrs as $name => $value ) {
							if ( in_array( $name, array( 'crossorigin', 'integrity', 'referrerpolicy' ), true ) || 0 === strpos( $name, 'data-' ) ) {
								$keep[ $name ] = $value;
							}
						}
						if ( 'module' === $type ) {
							$keep['type'] = 'module';
						}
						if ( $keep ) {
							self::$script_attrs[ $handle ] = $keep;
						}
					}
					wp_enqueue_script( $handle );
					if ( ! isset( $attrs['async'] ) && ! isset( $attrs['defer'] ) ) {
						$deps[] = $handle; // Inline code after a plain script file waits for it, as it would in the page.
					}
					return '';
				}

				$code = trim( (string) $m[2] );
				if ( '' !== $code && 'module' !== $type ) {
					$handle = 'sppjm-inline-' . substr( md5( $code ), 0, 12 );
					if ( ! wp_script_is( $handle, 'registered' ) ) {
						wp_register_script( $handle, false, array_values( array_unique( $deps ) ), SPPJM_VERSION, array( 'in_footer' => true ) );
						wp_add_inline_script( $handle, $code );
					}
					wp_enqueue_script( $handle );
				}
				return '';
			},
			$html
		);

		if ( ! empty( self::$script_attrs ) && ! has_filter( 'script_loader_tag', array( __CLASS__, 'script_attrs' ) ) ) {
			add_filter( 'script_loader_tag', array( __CLASS__, 'script_attrs' ), 10, 2 );
		}
		return (string) $html;
	}

	/**
	 * Put back the extra attributes a script file was written with (crossorigin, data-*...).
	 *
	 * @param string $tag    The <script> tag WordPress built.
	 * @param string $handle Script handle.
	 * @return string
	 */
	public static function script_attrs( $tag, $handle ) {
		if ( empty( self::$script_attrs[ $handle ] ) ) {
			return $tag;
		}
		$add = '';
		foreach ( self::$script_attrs[ $handle ] as $name => $value ) {
			if ( false !== strpos( $tag, ' ' . $name . '=' ) ) {
				continue;
			}
			$add .= ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		return '' === $add ? $tag : preg_replace( '#<script\b#', '<script' . $add, $tag, 1 );
	}

	/**
	 * [sppjm_sidebar side="right" post_id="123"]
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'side'    => 'right',
				'post_id' => 0,
			),
			$atts,
			'sppjm_sidebar'
		);

		$side = in_array( $atts['side'], SPPJM_Sidebars::SIDES, true ) ? $atts['side'] : 'right';

		$post_id = absint( $atts['post_id'] );
		if ( ! $post_id ) {
			// Outside a single post there is no page of our own; an add-on may still supply data.
			$post_id = is_singular() ? get_queried_object_id() : 0;
		}

		$mapping = SPPJM_Sidebars::get_mapping();
		if ( 'inactive' === $mapping[ $side ]['status'] ) {
			return '';
		}

		$sidebar_id = ( 'widget' === $mapping[ $side ]['status'] ) ? $mapping[ $side ]['id'] : '';
		$html       = self::render_side( $post_id, $side, $sidebar_id );

		if ( '' === $html ) {
			return '';
		}
		return wp_kses( '<div class="sppjm-sidebar sppjm-sidebar-' . esc_attr( $side ) . '">' . $html . '</div>', self::allowed_html() );
	}
}

/**
 * Template tag: print a page's sidebar blocks for one side.
 *
 * @param string $side    left|right.
 * @param int    $post_id Optional post ID (defaults to the current page).
 */
function sppjm_the_sidebar( $side = 'right', $post_id = 0 ) {
	$html = SPPJM_Frontend::shortcode(
		array(
			'side'    => $side,
			'post_id' => $post_id,
		)
	);
	echo wp_kses( $html, SPPJM_Frontend::allowed_html() );
}
