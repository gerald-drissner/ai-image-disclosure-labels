<?php
/**
 * Provenance metadata (Content Credentials / C2PA and IPTC digital source type).
 *
 * Reads provenance data that is already embedded in an uploaded image file, locally and
 * without any external request, and turns it into an AI status suggestion for the Media
 * Library. Nothing is cryptographically verified: the values are claims made by whoever
 * created or edited the file, and missing data proves nothing.
 *
 * @package GDAIIDL_Plugin
 * @since   3.1.0
 */

defined( 'ABSPATH' ) || exit;

final class GDAIIDL_Provenance {

	const OPTION_KEY = 'gdaiidl_provenance_settings';
	const META       = '_gdaiidl_provenance';

	/** Read at most this many bytes of a file (provenance data sits near the start). */
	const MAX_BYTES = 33554432;

	/** @var GDAIIDL_Provenance|null */
	private static $instance = null;

	/**
	 * Results read from uploads before other plugins could strip metadata, keyed by file path.
	 *
	 * @var array<string, array>
	 */
	private $pending = array();

	/**
	 * Return the module instance.
	 *
	 * @return GDAIIDL_Provenance
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'mode' => 'suggest',
		);
	}

	private function __construct() {
		add_action( 'admin_init', array( $this, 'register_settings' ) );

		/*
		 * Priority 1: read the original upload before image optimisation or privacy plugins
		 * (which commonly run at the default priority) remove metadata from the file.
		 */
		add_filter( 'wp_handle_upload', array( $this, 'capture_upload' ), 1, 2 );
		add_action( 'add_attachment', array( $this, 'store_for_new_attachment' ), 5 );

		add_action( 'manage_media_custom_column', array( $this, 'render_column_hint' ), 20, 2 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'add_attachment_field' ), 20, 2 );
		add_filter( 'bulk_actions-upload', array( $this, 'add_bulk_actions' ), 30 );
		add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk_action' ), 30, 3 );
		add_action( 'admin_notices', array( $this, 'render_bulk_notice' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                           */
	/* ------------------------------------------------------------------ */

	public function register_settings() {
		register_setting(
			'gdaiidl_settings_group',
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'default'           => self::defaults(),
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
			)
		);
	}

	/**
	 * Sanitize settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		$mode  = isset( $input['mode'] ) ? sanitize_key( (string) $input['mode'] ) : 'suggest';

		return array(
			'mode' => in_array( $mode, array( 'off', 'suggest', 'apply' ), true ) ? $mode : 'suggest',
		);
	}

	/**
	 * Current settings merged with defaults.
	 *
	 * @return array
	 */
	private function settings() {
		$stored = get_option( self::OPTION_KEY, array() );

		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Current mode: off, suggest or apply.
	 *
	 * @return string
	 */
	public function mode() {
		$settings = $this->settings();

		return in_array( $settings['mode'], array( 'off', 'suggest', 'apply' ), true ) ? $settings['mode'] : 'suggest';
	}

	/**
	 * Settings card on the plugin settings page.
	 *
	 * @return void
	 */
	public function render_settings_card() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$mode  = $this->mode();
		$modes = array(
			'suggest' => array(
				__( 'Suggest (recommended)', 'ai-image-disclosure-labels' ),
				__( 'New uploads are checked. The Media Library shows what the file declares and suggests an AI status; you decide.', 'ai-image-disclosure-labels' ),
			),
			'apply'   => array(
				__( 'Apply automatically', 'ai-image-disclosure-labels' ),
				__( 'If a new upload declares AI generation or AI modification and has no AI status yet, that status is set at once. “No AI used” is never set automatically.', 'ai-image-disclosure-labels' ),
			),
			'off'     => array(
				__( 'Off', 'ai-image-disclosure-labels' ),
				__( 'Uploads are not checked. The bulk action in the Media Library still works on demand.', 'ai-image-disclosure-labels' ),
			),
		);
		?>
		<section class="gd-ai-card gdaiidl-provenance-card" id="gdaiidl-provenance">
			<h2><?php esc_html_e( 'Content Credentials and IPTC source data', 'ai-image-disclosure-labels' ); ?></h2>
			<p><?php esc_html_e( 'Many AI tools and some cameras embed provenance data in the image file: C2PA Content Credentials (for example ChatGPT, Adobe Firefly, Google Gemini) or the IPTC digital source type. The plugin reads this data locally when an image is uploaded, before other plugins can remove metadata. Nothing is sent to an external service.', 'ai-image-disclosure-labels' ); ?></p>
			<div class="gd-ai-notice">
				<strong><?php esc_html_e( 'Embedded data is a claim, not proof.', 'ai-image-disclosure-labels' ); ?></strong>
				<p><?php esc_html_e( 'The plugin does not verify signatures. Many platforms strip this data when files are shared or downloaded, so a file without provenance data can still be AI-generated.', 'ai-image-disclosure-labels' ); ?></p>
			</div>
			<fieldset class="gdaiidl-provenance-modes">
				<?php foreach ( $modes as $key => $text ) : ?>
					<label class="gd-ai-toggle-field">
						<input type="radio" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[mode]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $mode, $key ); ?>>
						<span><strong><?php echo esc_html( $text[0] ); ?></strong><small><?php echo esc_html( $text[1] ); ?></small></span>
					</label>
				<?php endforeach; ?>
			</fieldset>
			<p class="description"><?php esc_html_e( 'Existing images: select them in the Media Library list view and use the bulk action “Read Content Credentials”, then “Apply Content Credentials suggestion”.', 'ai-image-disclosure-labels' ); ?></p>
		</section>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Detection                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * IPTC digital source type → AI status suggestion.
	 *
	 * @return array<string, string>
	 */
	private static function source_type_map() {
		return array(
			'trainedalgorithmicmedia'             => 'generated',
			'compositewithtrainedalgorithmicmedia' => 'modified',
			'digitalcapture'                      => 'no-ai',
			'computationalcapture'                => 'no-ai',
			'negativefilm'                        => 'no-ai',
			'positivefilm'                        => 'no-ai',
			'print'                               => 'no-ai',
			'humanedits'                          => 'no-ai',
			'minorhumanedits'                     => 'no-ai',
			'digitalart'                          => 'no-ai',
			'algorithmicallyenhanced'             => '',
			'algorithmicmedia'                    => '',
			'compositesynthetic'                  => '',
			'composite'                           => '',
			'screencapture'                       => '',
			'datadrivenmedia'                     => '',
			'virtualrecording'                    => '',
		);
	}

	/**
	 * Readable names of IPTC digital source types.
	 *
	 * @param string $type Lower-case type.
	 * @return string
	 */
	private static function source_type_label( $type ) {
		$labels = array(
			'trainedalgorithmicmedia'             => __( 'created by generative AI', 'ai-image-disclosure-labels' ),
			'compositewithtrainedalgorithmicmedia' => __( 'composite including generative AI', 'ai-image-disclosure-labels' ),
			'algorithmicallyenhanced'             => __( 'algorithmically enhanced', 'ai-image-disclosure-labels' ),
			'algorithmicmedia'                    => __( 'created algorithmically (not trained AI)', 'ai-image-disclosure-labels' ),
			'compositesynthetic'                  => __( 'composite of synthetic elements', 'ai-image-disclosure-labels' ),
			'composite'                           => __( 'composite', 'ai-image-disclosure-labels' ),
			'digitalcapture'                      => __( 'camera capture', 'ai-image-disclosure-labels' ),
			'computationalcapture'                => __( 'computational camera capture', 'ai-image-disclosure-labels' ),
			'negativefilm'                        => __( 'scanned film negative', 'ai-image-disclosure-labels' ),
			'positivefilm'                        => __( 'scanned slide', 'ai-image-disclosure-labels' ),
			'print'                               => __( 'scanned print', 'ai-image-disclosure-labels' ),
			'humanedits'                          => __( 'edited by a person', 'ai-image-disclosure-labels' ),
			'minorhumanedits'                     => __( 'minor edits by a person', 'ai-image-disclosure-labels' ),
			'digitalart'                          => __( 'digital art made by a person', 'ai-image-disclosure-labels' ),
			'screencapture'                       => __( 'screenshot', 'ai-image-disclosure-labels' ),
		);

		return isset( $labels[ $type ] ) ? $labels[ $type ] : $type;
	}

	/**
	 * Generators recognised in Content Credentials, most specific first.
	 *
	 * @return array<string, string> Search string => display name.
	 */
	private static function known_generators() {
		return array(
			'ChatGPT'            => 'ChatGPT',
			'DALL-E'             => 'OpenAI DALL·E',
			'DALL·E'             => 'OpenAI DALL·E',
			'Sora'               => 'OpenAI Sora',
			'OpenAI'             => 'OpenAI',
			'Adobe Firefly'      => 'Adobe Firefly',
			'Firefly'            => 'Adobe Firefly',
			'Photoshop'          => 'Adobe Photoshop',
			'Lightroom'          => 'Adobe Lightroom',
			'Gemini'             => 'Google Gemini',
			'Imagen'             => 'Google Imagen',
			'Pixel'              => 'Google Pixel',
			'Google'             => 'Google',
			'Bing Image Creator' => 'Microsoft Bing Image Creator',
			'Microsoft Designer' => 'Microsoft Designer',
			'Microsoft'          => 'Microsoft',
			'Midjourney'         => 'Midjourney',
			'Meta AI'            => 'Meta AI',
			'Stability'          => 'Stability AI',
			'Ideogram'           => 'Ideogram',
			'Leonardo'           => 'Leonardo.Ai',
			'Runway'             => 'Runway',
			'Canva'              => 'Canva',
			'Samsung'            => 'Samsung',
			'Truepic'            => 'Truepic',
			'Leica'              => 'Leica',
			'Nikon'              => 'Nikon',
			'Sony'               => 'Sony',
		);
	}

	/**
	 * Collect the C2PA manifest store bytes from a JPEG, PNG or WebP file.
	 *
	 * @param string $data File bytes.
	 * @return string Manifest bytes, or '' when none were found.
	 */
	private static function c2pa_bytes( $data ) {
		$length = strlen( $data );
		$out    = '';

		if ( $length > 4 && "\xFF\xD8" === substr( $data, 0, 2 ) ) {
			/* JPEG: JUMBF boxes travel in APP11 segments with the common identifier “JP”. */
			$pos = 2;
			while ( $pos + 4 <= $length && "\xFF" === $data[ $pos ] ) {
				$marker = ord( $data[ $pos + 1 ] );
				if ( 0xDA === $marker || 0xD9 === $marker ) {
					break;
				}
				if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) || 0xFF === $marker ) {
					$pos += ( 0xFF === $marker ) ? 1 : 2;
					continue;
				}
				$segment = unpack( 'n', substr( $data, $pos + 2, 2 ) );
				$segment = is_array( $segment ) ? (int) $segment[1] : 0;
				if ( $segment < 2 ) {
					break;
				}
				if ( 0xEB === $marker && 'JP' === substr( $data, $pos + 4, 2 ) ) {
					$out .= substr( $data, $pos + 4, $segment - 2 );
				}
				$pos += 2 + $segment;
			}
		} elseif ( $length > 8 && "\x89PNG\r\n\x1a\n" === substr( $data, 0, 8 ) ) {
			/* PNG: the manifest store sits in a caBX chunk. */
			$pos = 8;
			while ( $pos + 12 <= $length ) {
				$chunk = unpack( 'N', substr( $data, $pos, 4 ) );
				$chunk = is_array( $chunk ) ? (int) $chunk[1] : 0;
				$type  = substr( $data, $pos + 4, 4 );
				if ( 'caBX' === $type ) {
					$out .= substr( $data, $pos + 8, $chunk );
				}
				if ( 'IEND' === $type || $chunk < 0 ) {
					break;
				}
				$pos += 12 + $chunk;
			}
		} elseif ( $length > 12 && 'RIFF' === substr( $data, 0, 4 ) && 'WEBP' === substr( $data, 8, 4 ) ) {
			/* WebP: dedicated C2PA chunk. */
			$pos = 12;
			while ( $pos + 8 <= $length ) {
				$type  = substr( $data, $pos, 4 );
				$chunk = unpack( 'V', substr( $data, $pos + 4, 4 ) );
				$chunk = is_array( $chunk ) ? (int) $chunk[1] : 0;
				if ( 'C2PA' === $type ) {
					$out .= substr( $data, $pos + 8, $chunk );
				}
				$pos += 8 + $chunk + ( $chunk & 1 );
			}
		} elseif ( false !== strpos( $data, 'jumb' ) && false !== strpos( $data, 'c2pa' ) ) {
			/* Other containers (AVIF, HEIF, TIFF …): fall back to the whole file. */
			$out = $data;
		}

		return ( '' !== $out && false !== stripos( $out, 'c2pa' ) ) ? $out : '';
	}

	/**
	 * First XMP packet in the file.
	 *
	 * @param string $data File bytes.
	 * @return string
	 */
	private static function xmp_packet( $data ) {
		$start = strpos( $data, '<x:xmpmeta' );
		if ( false === $start ) {
			return '';
		}
		$end = strpos( $data, '</x:xmpmeta>', $start );

		return false === $end ? '' : substr( $data, $start, min( $end - $start + 12, 262144 ) );
	}

	/**
	 * Read provenance data from an image file.
	 *
	 * @param string $file Absolute path.
	 * @return array{checked:int,c2pa:bool,xmp:bool,types:string[],generator:string,suggestion:string,verified:bool,source:string}
	 */
	public static function detect_file( $file ) {
		$result = array(
			'checked'    => time(),
			'c2pa'       => false,
			'xmp'        => false,
			'types'      => array(),
			'generator'  => '',
			'suggestion' => '',
			'verified'   => false,
			'source'     => '',
		);

		$file = (string) $file;
		if ( '' === $file || ! is_file( $file ) || ! is_readable( $file ) ) {
			$result['source'] = 'missing';
			return $result;
		}

		$size = (int) filesize( $file );
		$data = (string) file_get_contents( $file, false, null, 0, max( 0, min( $size, self::MAX_BYTES ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file, binary read.
		if ( '' === $data ) {
			return $result;
		}

		$manifest = self::c2pa_bytes( $data );
		$xmp      = self::xmp_packet( $data );
		unset( $data );

		$result['c2pa'] = '' !== $manifest;
		$result['xmp']  = false !== stripos( $xmp, 'DigitalSourceType' );

		$types = array();
		if ( preg_match_all( '~digitalsourcetype/([A-Za-z]{4,60})~i', $manifest . ' ' . $xmp, $matches ) ) {
			$map = self::source_type_map();
			foreach ( $matches[1] as $type ) {
				$type = strtolower( $type );
				if ( isset( $map[ $type ] ) ) {
					$types[ $type ] = true;
				}
			}
		}
		$result['types'] = array_keys( $types );

		/*
		 * Tool name: in Content Credentials anywhere in the manifest; in XMP only from the fields
		 * that name a tool (namespace prefixes such as “photoshop:” would otherwise match).
		 */
		$haystack = $manifest;
		if ( '' === $haystack && '' !== $xmp && preg_match_all( '~(?:xmp:CreatorTool|photoshop:Credit|Iptc4xmpExt:AISystemUsed)(?:="([^"]*)"|>\s*(?:<[^>]+>\s*)*([^<]+))~', $xmp, $tool ) ) {
			$haystack = implode( ' ', array_merge( $tool[1], $tool[2] ) );
		}
		if ( '' !== $haystack ) {
			foreach ( self::known_generators() as $needle => $name ) {
				if ( false !== stripos( $haystack, $needle ) ) {
					$result['generator'] = $name;
					break;
				}
			}
		}

		$result['source']     = $result['c2pa'] ? 'c2pa' : ( $result['xmp'] ? 'iptc' : '' );
		$result['suggestion'] = self::suggestion_for_types( $result['types'] );

		return $result;
	}

	/**
	 * Strongest suggestion among the declared types: generated > modified > no-ai.
	 *
	 * @param string[] $types Lower-case types.
	 * @return string
	 */
	private static function suggestion_for_types( $types ) {
		$map  = self::source_type_map();
		$rank = array(
			'generated' => 3,
			'modified'  => 2,
			'no-ai'     => 1,
		);
		$best = '';

		foreach ( (array) $types as $type ) {
			$candidate = isset( $map[ $type ] ) ? $map[ $type ] : '';
			if ( '' !== $candidate && ( '' === $best || $rank[ $candidate ] > $rank[ $best ] ) ) {
				$best = $candidate;
			}
		}

		return $best;
	}

	/* ------------------------------------------------------------------ */
	/* Upload flow                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Read the uploaded file before other plugins can strip its metadata.
	 *
	 * @param array  $upload  Upload data (file, url, type).
	 * @param string $context Upload or sideload.
	 * @return array
	 */
	public function capture_upload( $upload, $context = 'upload' ) {
		unset( $context );
		if ( 'off' === $this->mode() || ! is_array( $upload ) || empty( $upload['file'] ) || empty( $upload['type'] ) ) {
			return $upload;
		}
		if ( 0 !== strpos( (string) $upload['type'], 'image/' ) ) {
			return $upload;
		}

		$this->pending[ (string) $upload['file'] ] = self::detect_file( (string) $upload['file'] );

		return $upload;
	}

	/**
	 * Store the result for a new attachment and apply the suggestion when configured.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function store_for_new_attachment( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( 'off' === $this->mode() || 0 !== strpos( (string) get_post_mime_type( $attachment_id ), 'image/' ) ) {
			return;
		}

		$file   = (string) get_attached_file( $attachment_id );
		$result = isset( $this->pending[ $file ] ) ? $this->pending[ $file ] : self::detect_file( $file );
		unset( $this->pending[ $file ] );

		update_post_meta( $attachment_id, self::META, $result );

		if ( 'apply' === $this->mode() && in_array( $result['suggestion'], array( 'generated', 'modified' ), true ) && class_exists( 'GDAIIDL_Plugin' ) ) {
			$plugin = GDAIIDL_Plugin::instance();
			if ( '' === $plugin->get_attachment_ai_status( $attachment_id ) ) {
				$plugin->set_attachment_ai_status( $attachment_id, $result['suggestion'], false );
			}
		}
	}

	/**
	 * Read an existing attachment again (original file where WordPress kept one).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array
	 */
	public function scan_attachment( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$file          = function_exists( 'wp_get_original_image_path' ) ? (string) wp_get_original_image_path( $attachment_id ) : '';
		if ( '' === $file || ! is_file( $file ) ) {
			$file = (string) get_attached_file( $attachment_id );
		}

		$result = self::detect_file( $file );
		update_post_meta( $attachment_id, self::META, $result );

		return $result;
	}

	/**
	 * Stored result for an attachment, or null if the file was never checked.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array|null
	 */
	public function get_result( $attachment_id ) {
		$result = get_post_meta( (int) $attachment_id, self::META, true );

		return is_array( $result ) && isset( $result['checked'] ) ? $result : null;
	}

	/* ------------------------------------------------------------------ */
	/* Media Library                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Short human-readable summary.
	 *
	 * @param array $result Detection result.
	 * @return string
	 */
	private function summary( $result ) {
		if ( 'missing' === ( $result['source'] ?? '' ) ) {
			return __( 'File not available on this server', 'ai-image-disclosure-labels' );
		}
		if ( empty( $result['c2pa'] ) && empty( $result['types'] ) ) {
			return __( 'No provenance data found', 'ai-image-disclosure-labels' );
		}

		$parts = array();
		foreach ( (array) $result['types'] as $type ) {
			$parts[] = self::source_type_label( $type );
		}
		if ( empty( $parts ) ) {
			$parts[] = __( 'no digital source type declared', 'ai-image-disclosure-labels' );
		}

		$prefix = ! empty( $result['c2pa'] ) ? __( 'Content Credentials', 'ai-image-disclosure-labels' ) : __( 'IPTC metadata', 'ai-image-disclosure-labels' );
		$text   = $prefix . ': ' . implode( ', ', array_unique( $parts ) );
		if ( ! empty( $result['generator'] ) ) {
			/* translators: %s: name of the tool named in the provenance data, e.g. ChatGPT. */
			$text .= ' · ' . sprintf( __( 'tool: %s', 'ai-image-disclosure-labels' ), $result['generator'] );
		}

		return $text;
	}

	/**
	 * Label of a status key.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private function status_label( $status ) {
		$labels = array(
			'generated' => __( 'AI-generated', 'ai-image-disclosure-labels' ),
			'modified'  => __( 'AI-modified', 'ai-image-disclosure-labels' ),
			'no-ai'     => __( 'No AI used', 'ai-image-disclosure-labels' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : '';
	}

	/**
	 * Hint below the AI status in the Media Library list view.
	 *
	 * @param string $column_name Column.
	 * @param int    $post_id     Attachment ID.
	 * @return void
	 */
	public function render_column_hint( $column_name, $post_id ) {
		if ( 'gdaiidl_ai_status' !== $column_name ) {
			return;
		}
		$result = $this->get_result( $post_id );
		if ( ! $result || ( empty( $result['c2pa'] ) && empty( $result['types'] ) ) ) {
			return;
		}

		echo '<br><small class="gdaiidl-provenance-hint" title="' . esc_attr__( 'Embedded provenance data, not verified', 'ai-image-disclosure-labels' ) . '">' . esc_html( $this->summary( $result ) ) . '</small>';

		$status = class_exists( 'GDAIIDL_Plugin' ) ? GDAIIDL_Plugin::instance()->get_attachment_ai_status( $post_id ) : '';
		if ( '' === $status && '' !== $result['suggestion'] ) {
			/* translators: %s: suggested AI status, e.g. AI-generated. */
			echo '<br><small class="gdaiidl-provenance-suggestion"><strong>' . esc_html( sprintf( __( 'Suggested: %s', 'ai-image-disclosure-labels' ), $this->status_label( $result['suggestion'] ) ) ) . '</strong></small>';
		}
	}

	/**
	 * Read-only field in the attachment details.
	 *
	 * @param array   $form_fields Fields.
	 * @param WP_Post $post        Attachment.
	 * @return array
	 */
	public function add_attachment_field( $form_fields, $post ) {
		if ( ! ( $post instanceof WP_Post ) || 0 !== strpos( (string) $post->post_mime_type, 'image/' ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $form_fields;
		}
		$result = $this->get_result( $post->ID );
		if ( ! $result ) {
			return $form_fields;
		}

		$html = '<p class="gdaiidl-provenance-summary">' . esc_html( $this->summary( $result ) ) . '</p>';
		if ( '' !== $result['suggestion'] ) {
			$status = class_exists( 'GDAIIDL_Plugin' ) ? GDAIIDL_Plugin::instance()->get_attachment_ai_status( $post->ID ) : '';
			if ( '' === $status ) {
				/* translators: %s: suggested AI status. */
				$html .= '<p><strong>' . esc_html( sprintf( __( 'Suggested AI status: %s', 'ai-image-disclosure-labels' ), $this->status_label( $result['suggestion'] ) ) ) . '</strong> ' . esc_html__( 'Choose it under “AI status” to apply it.', 'ai-image-disclosure-labels' ) . '</p>';
			}
		}
		if ( ! empty( $result['c2pa'] ) ) {
			$html .= '<p class="description">' . esc_html__( 'Not cryptographically verified. To check the signature, upload the original file at contentcredentials.org/verify.', 'ai-image-disclosure-labels' ) . '</p>';
		}

		$form_fields['gdaiidl_provenance'] = array(
			'label' => __( 'Provenance data', 'ai-image-disclosure-labels' ),
			'input' => 'html',
			'html'  => $html,
		);

		return $form_fields;
	}

	/**
	 * Bulk actions.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public function add_bulk_actions( $actions ) {
		if ( current_user_can( 'upload_files' ) ) {
			$actions['gdaiidl_provenance_scan']  = __( 'Read Content Credentials', 'ai-image-disclosure-labels' );
			$actions['gdaiidl_provenance_apply'] = __( 'Apply Content Credentials suggestion', 'ai-image-disclosure-labels' );
		}

		return $actions;
	}

	/**
	 * Handle the bulk actions.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Action.
	 * @param int[]  $post_ids Attachment IDs.
	 * @return string
	 */
	public function handle_bulk_action( $redirect, $action, $post_ids ) {
		if ( ! in_array( $action, array( 'gdaiidl_provenance_scan', 'gdaiidl_provenance_apply' ), true ) || ! current_user_can( 'upload_files' ) ) {
			return $redirect;
		}

		$plugin = class_exists( 'GDAIIDL_Plugin' ) ? GDAIIDL_Plugin::instance() : null;
		$found  = 0;
		$done   = 0;
		$ids    = array_slice( array_map( 'absint', (array) $post_ids ), 0, 500 );

		foreach ( $ids as $id ) {
			if ( ! $id || ! current_user_can( 'edit_post', $id ) || 0 !== strpos( (string) get_post_mime_type( $id ), 'image/' ) ) {
				continue;
			}
			$result = ( 'gdaiidl_provenance_scan' === $action || ! $this->get_result( $id ) ) ? $this->scan_attachment( $id ) : $this->get_result( $id );
			if ( ! empty( $result['c2pa'] ) || ! empty( $result['types'] ) ) {
				++$found;
			}
			if ( 'gdaiidl_provenance_apply' === $action && $plugin && '' !== $result['suggestion'] && '' === $plugin->get_attachment_ai_status( $id ) ) {
				if ( $plugin->set_attachment_ai_status( $id, $result['suggestion'], false ) ) {
					++$done;
				}
			}
		}

		if ( $done > 0 && $plugin && method_exists( $plugin, 'flush_disclosure_caches' ) ) {
			$plugin->flush_disclosure_caches();
		}

		return add_query_arg(
			array(
				'gdaiidl_prov_checked' => count( $ids ),
				'gdaiidl_prov_found'   => $found,
				'gdaiidl_prov_applied' => $done,
				'gdaiidl_prov_action'  => 'gdaiidl_provenance_apply' === $action ? 'apply' : 'scan',
			),
			remove_query_arg( array( 'gdaiidl_prov_checked', 'gdaiidl_prov_found', 'gdaiidl_prov_applied', 'gdaiidl_prov_action' ), $redirect )
		);
	}

	/**
	 * Notice after a bulk action.
	 *
	 * @return void
	 */
	public function render_bulk_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( ! isset( $_GET['gdaiidl_prov_checked'] ) || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$checked = absint( $_GET['gdaiidl_prov_checked'] );
		$found   = isset( $_GET['gdaiidl_prov_found'] ) ? absint( $_GET['gdaiidl_prov_found'] ) : 0;
		$applied = isset( $_GET['gdaiidl_prov_applied'] ) ? absint( $_GET['gdaiidl_prov_applied'] ) : 0;
		$apply   = isset( $_GET['gdaiidl_prov_action'] ) && 'apply' === sanitize_key( wp_unslash( $_GET['gdaiidl_prov_action'] ) );
		// phpcs:enable

		/* translators: 1: number of checked files, 2: number of files with provenance data. */
		$text = sprintf( __( 'Content Credentials: %1$d file(s) checked, %2$d with provenance data.', 'ai-image-disclosure-labels' ), $checked, $found );
		if ( $apply ) {
			/* translators: %d: number of files whose AI status was set. */
			$text .= ' ' . sprintf( __( 'AI status set for %d file(s).', 'ai-image-disclosure-labels' ), $applied );
		}

		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}
}
