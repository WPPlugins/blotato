<?php
/**
 * Blotato > Create: sources (content pulled from a link or text) and visuals (images and videos from templates).
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates sources and visuals in Blotato, shows their progress, and brings the results into WordPress.
 *
 * Blotato has no list of past sources or visuals, so the last few the user made
 * are kept in their user meta. Making a visual uses Blotato credits; the form says
 * so and asks before sending.
 */
class Blotato_AS_Create_Page {

	const PAGE = 'blotato-create';

	const RECENT_SOURCES = 'blotato_as_recent_sources';
	const RECENT_VISUALS = 'blotato_as_recent_visuals';

	const URL_TYPES  = array( 'article', 'youtube', 'tiktok', 'pdf', 'audio', 'twitter' );
	const TEXT_TYPES = array( 'text', 'perplexity-query' );

	/**
	 * Register form handlers.
	 */
	public static function init() {
		add_action( 'admin_post_blotato_as_create_source', array( __CLASS__, 'handle_create_source' ) );
		add_action( 'admin_post_blotato_as_source_draft', array( __CLASS__, 'handle_source_draft' ) );
		add_action( 'admin_post_blotato_as_create_visual', array( __CLASS__, 'handle_create_visual' ) );
		add_action( 'admin_post_blotato_as_delete_visual', array( __CLASS__, 'handle_delete_visual' ) );
		add_action( 'admin_post_blotato_as_visual_to_media', array( __CLASS__, 'handle_visual_to_media' ) );
	}

	/**
	 * Source types and their labels.
	 *
	 * @return array<string,string>
	 */
	private static function source_types() {
		return array(
			'article'          => __( 'Web page (article)', 'blotato' ),
			'youtube'          => __( 'YouTube video (English captions)', 'blotato' ),
			'tiktok'           => __( 'TikTok video (English captions)', 'blotato' ),
			'pdf'              => __( 'PDF (link)', 'blotato' ),
			'audio'            => __( 'Audio file (link)', 'blotato' ),
			'twitter'          => __( 'Post on X', 'blotato' ),
			'text'             => __( 'My own text', 'blotato' ),
			'perplexity-query' => __( 'Research a question on the web', 'blotato' ),
		);
	}

	/**
	 * Remember an item in the current user's recent list (newest first, 10 kept).
	 *
	 * @param string $key   User meta key.
	 * @param string $id    ID.
	 * @param string $label Label.
	 */
	private static function remember( $key, $id, $label ) {
		$user   = get_current_user_id();
		$recent = get_user_meta( $user, $key, true );
		$recent = is_array( $recent ) ? $recent : array();
		$recent = array_values(
			array_filter(
				$recent,
				static function ( $item ) use ( $id ) {
					return is_array( $item ) && isset( $item['id'] ) && $item['id'] !== $id;
				}
			)
		);
		array_unshift(
			$recent,
			array(
				'id'    => $id,
				'label' => $label,
				'time'  => time(),
			)
		);
		update_user_meta( $user, $key, array_slice( $recent, 0, 10 ) );
	}

	/**
	 * Remove an item from the current user's recent list.
	 *
	 * @param string $key User meta key.
	 * @param string $id  ID.
	 */
	private static function forget( $key, $id ) {
		$user   = get_current_user_id();
		$recent = get_user_meta( $user, $key, true );
		if ( ! is_array( $recent ) ) {
			return;
		}
		update_user_meta(
			$user,
			$key,
			array_values(
				array_filter(
					$recent,
					static function ( $item ) use ( $id ) {
						return is_array( $item ) && isset( $item['id'] ) && $item['id'] !== $id;
					}
				)
			)
		);
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( Blotato_AS_Pages::CAPABILITY ) ) {
			return;
		}
		$tab = 'visuals' === Blotato_AS_Pages::field( 'tab' ) ? 'visuals' : 'sources';
		?>
		<div class="wrap blotato-as-page">
			<h1><?php esc_html_e( 'Create with Blotato', 'blotato' ); ?></h1>
			<?php Blotato_AS_Pages::render_notice(); ?>
			<?php if ( Blotato_AS_Pages::require_key() ) : ?>
				<nav class="nav-tab-wrapper">
					<a href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE ) ); ?>" class="nav-tab <?php echo 'sources' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Sources', 'blotato' ); ?></a>
					<a href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'visuals' ) ) ); ?>" class="nav-tab <?php echo 'visuals' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Visuals', 'blotato' ); ?></a>
				</nav>
				<?php
				$api = Blotato_AS_API::from_settings();
				if ( 'visuals' === $tab ) {
					$visual = Blotato_AS_Pages::field( 'visual' );
					if ( '' !== $visual ) {
						self::render_visual( $api, $visual );
					} else {
						self::render_visual_form( $api );
						self::render_recent( self::RECENT_VISUALS, 'visuals', 'visual' );
					}
				} else {
					$source = Blotato_AS_Pages::field( 'source' );
					if ( '' !== $source ) {
						self::render_source( $api, $source );
					} else {
						self::render_source_form();
						self::render_recent( self::RECENT_SOURCES, 'sources', 'source' );
					}
				}
				?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The current user's recent sources or visuals.
	 *
	 * @param string $key  User meta key.
	 * @param string $tab  Tab.
	 * @param string $arg  Query argument for one item.
	 */
	private static function render_recent( $key, $tab, $arg ) {
		$recent = get_user_meta( get_current_user_id(), $key, true );
		if ( empty( $recent ) || ! is_array( $recent ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Your recent ones', 'blotato' ) . '</h2><ul class="blotato-as-list">';
		foreach ( $recent as $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) ) {
				continue;
			}
			$url = Blotato_AS_Pages::url(
				self::PAGE,
				array(
					'tab' => $tab,
					$arg  => (string) $item['id'],
				)
			);
			echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( (string) $item['label'] ) . '</a> <span class="description">' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $item['time'] ) ) . '</span></li>';
		}
		echo '</ul>';
	}

	/**
	 * Form to create a source.
	 */
	private static function render_source_form() {
		?>
		<p><?php esc_html_e( 'Pull the text out of a web page, video, PDF or audio file, or research a question, and optionally have AI rework it. Use the result for a blog post or social posts.', 'blotato' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="blotato_as_create_source" />
			<?php wp_nonce_field( 'blotato_as_create_source' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="blotato-as-source-type"><?php esc_html_e( 'From', 'blotato' ); ?></label></th>
					<td>
						<select id="blotato-as-source-type" name="source_type">
							<?php foreach ( self::source_types() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="blotato-as-source-url"><?php esc_html_e( 'Link', 'blotato' ); ?></label></th>
					<td><input type="url" id="blotato-as-source-url" name="source_url" class="large-text" placeholder="https://" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="blotato-as-source-text"><?php esc_html_e( 'Text or question', 'blotato' ); ?></label></th>
					<td>
						<textarea id="blotato-as-source-text" name="source_text" rows="4" class="large-text"></textarea>
						<p class="description"><?php esc_html_e( 'Fill in the link for web pages, videos, PDFs, audio and posts on X. Fill in the text for "My own text" and for research.', 'blotato' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="blotato-as-source-instructions"><?php esc_html_e( 'AI instructions (optional)', 'blotato' ); ?></label></th>
					<td><textarea id="blotato-as-source-instructions" name="instructions" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'For example: Summarize in 5 bullet points', 'blotato' ); ?>"></textarea></td>
				</tr>
			</table>
			<?php submit_button( __( 'Get content', 'blotato' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Whether a status means the work is still going.
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	private static function in_progress( $status ) {
		return in_array( $status, array( 'queued', 'processing', 'queueing', 'generating-script', 'script-ready', 'generating-media', 'media-ready', 'exporting' ), true );
	}

	/**
	 * "Still working" with a refresh link; the page also refreshes itself.
	 *
	 * @param string $url     Page to reload.
	 * @param string $message Message.
	 */
	private static function render_waiting( $url, $message ) {
		echo '<p class="blotato-as-waiting" data-blotato-refresh="15"><span class="spinner is-active"></span> ' . esc_html( $message ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Check again', 'blotato' ) . '</a></p>';
	}

	/**
	 * One source.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @param string         $id  Source ID.
	 */
	private static function render_source( $api, $id ) {
		echo '<p><a href="' . esc_url( Blotato_AS_Pages::url( self::PAGE ) ) . '">&larr; ' . esc_html__( 'Back to sources', 'blotato' ) . '</a></p>';
		$source = $api->get_source( $id );
		if ( is_wp_error( $source ) ) {
			Blotato_AS_Pages::error( $source->get_error_message() );
			return;
		}
		$status = isset( $source['status'] ) ? (string) $source['status'] : '';
		$url    = Blotato_AS_Pages::url( self::PAGE, array( 'source' => $id ) );
		if ( self::in_progress( $status ) ) {
			self::render_waiting( $url, __( 'Blotato is getting the content. This usually takes under a minute.', 'blotato' ) );
			return;
		}
		if ( 'completed' !== $status ) {
			Blotato_AS_Pages::error( ! empty( $source['message'] ) ? (string) $source['message'] : __( 'Blotato couldn\'t get the content.', 'blotato' ) );
			return;
		}
		$title   = isset( $source['title'] ) ? (string) $source['title'] : '';
		$content = isset( $source['content'] ) ? (string) $source['content'] : '';
		?>
		<h2><?php echo esc_html( '' !== $title ? $title : __( 'Content', 'blotato' ) ); ?></h2>
		<?php if ( ! empty( $source['referenceUrl'] ) ) : ?>
			<p><a href="<?php echo esc_url( $source['referenceUrl'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $source['referenceUrl'] ); ?></a></p>
		<?php endif; ?>
		<textarea class="large-text code" rows="16" readonly aria-label="<?php esc_attr_e( 'Content', 'blotato' ); ?>"><?php echo esc_textarea( $content ); ?></textarea>
		<?php if ( current_user_can( 'edit_posts' ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="blotato_as_source_draft" />
				<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
				<?php wp_nonce_field( 'blotato_as_source_draft_' . $id ); ?>
				<?php submit_button( __( 'Create a draft post from this', 'blotato' ), 'secondary' ); ?>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * Form to create a visual.
	 *
	 * @param Blotato_AS_API $api Client.
	 */
	private static function render_visual_form( $api ) {
		$search    = Blotato_AS_Pages::field( 'search' );
		$templates = $api->list_visual_templates( $search );
		$credits   = $api->get_credits();
		?>
		<p><?php esc_html_e( 'Make an image, carousel or video from one of Blotato\'s templates. Describe what you want and AI fills in the template.', 'blotato' ); ?></p>
		<?php if ( ! is_wp_error( $credits ) && isset( $credits['creditsRemaining'] ) ) : ?>
			<p>
				<?php
				printf(
					/* translators: 1: number of credits, 2: link to the Account page. */
					esc_html__( 'Making a visual uses Blotato credits. You have %1$s. %2$s', 'blotato' ),
					'<strong>' . esc_html( number_format_i18n( (int) $credits['creditsRemaining'] ) ) . '</strong>',
					'<a href="' . esc_url( Blotato_AS_Pages::url( Blotato_AS_Account_Page::PAGE ) ) . '">' . esc_html__( 'Credits', 'blotato' ) . '</a>'
				);
				?>
			</p>
		<?php endif; ?>
		<form method="get" class="blotato-as-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
			<input type="hidden" name="tab" value="visuals" />
			<input type="search" name="search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search templates', 'blotato' ); ?>" aria-label="<?php esc_attr_e( 'Search templates', 'blotato' ); ?>" />
			<?php submit_button( __( 'Search', 'blotato' ), 'secondary', '', false ); ?>
		</form>
		<?php
		if ( is_wp_error( $templates ) ) {
			Blotato_AS_Pages::error( $templates->get_error_message() );
			return;
		}
		$items = isset( $templates['items'] ) && is_array( $templates['items'] ) ? $templates['items'] : array();
		if ( empty( $items ) ) {
			echo '<p><em>' . esc_html__( 'No templates found.', 'blotato' ) . '</em></p>';
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-blotato-confirm="<?php esc_attr_e( 'Make this visual? It uses Blotato credits. Video templates with AI images use more.', 'blotato' ); ?>">
			<input type="hidden" name="action" value="blotato_as_create_visual" />
			<?php wp_nonce_field( 'blotato_as_create_visual' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Template', 'blotato' ); ?></th>
					<td>
						<fieldset class="blotato-as-templates">
							<?php foreach ( $items as $i => $template ) : ?>
								<?php
								if ( empty( $template['id'] ) ) {
									continue;
								}
								?>
								<label>
									<input type="radio" name="template" value="<?php echo esc_attr( (string) $template['id'] ); ?>" <?php checked( 0, $i ); ?> />
									<strong><?php echo esc_html( ! empty( $template['name'] ) ? (string) $template['name'] : (string) $template['id'] ); ?></strong>
									<?php if ( ! empty( $template['description'] ) ) : ?>
										<span class="description"><?php echo esc_html( Blotato_AS_Pages::snippet( (string) $template['description'], 30 ) ); ?></span>
									<?php endif; ?>
								</label><br />
							<?php endforeach; ?>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="blotato-as-visual-prompt"><?php esc_html_e( 'Describe it', 'blotato' ); ?></label></th>
					<td><textarea id="blotato-as-visual-prompt" name="prompt" rows="4" class="large-text" placeholder="<?php esc_attr_e( 'For example: A 5-slide carousel with tips for remote workers, in blue tones', 'blotato' ); ?>"></textarea></td>
				</tr>
				<tr>
					<th scope="row"><label for="blotato-as-visual-title"><?php esc_html_e( 'Title (optional)', 'blotato' ); ?></label></th>
					<td><input type="text" id="blotato-as-visual-title" name="title" class="regular-text" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Brand', 'blotato' ); ?></th>
					<td><label><input type="checkbox" name="brand_kit" value="1" /> <?php esc_html_e( 'Use my brand kit from Blotato', 'blotato' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="blotato-as-visual-inputs"><?php esc_html_e( 'Template inputs (advanced)', 'blotato' ); ?></label></th>
					<td>
						<textarea id="blotato-as-visual-inputs" name="inputs" rows="3" class="large-text code" placeholder="{}"></textarea>
						<p class="description"><?php esc_html_e( 'Optional JSON. Values set here win over what AI fills in. See each template\'s inputs in the Blotato help center.', 'blotato' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Make visual', 'blotato' ) ); ?>
		</form>
		<?php
	}

	/**
	 * One visual.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @param string         $id  Visual ID.
	 */
	private static function render_visual( $api, $id ) {
		echo '<p><a href="' . esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'visuals' ) ) ) . '">&larr; ' . esc_html__( 'Back to visuals', 'blotato' ) . '</a></p>';
		$response = $api->get_visual( $id );
		if ( is_wp_error( $response ) || empty( $response['item'] ) ) {
			Blotato_AS_Pages::error( is_wp_error( $response ) ? $response->get_error_message() : __( 'That visual wasn\'t found.', 'blotato' ) );
			return;
		}
		$item   = $response['item'];
		$status = isset( $item['status'] ) ? (string) $item['status'] : '';
		$url    = Blotato_AS_Pages::url(
			self::PAGE,
			array(
				'tab'    => 'visuals',
				'visual' => $id,
			)
		);
		if ( ! empty( $item['error'] ) ) {
			Blotato_AS_Pages::error( (string) $item['error'] );
		} elseif ( 'creation-from-template-failed' === $status ) {
			Blotato_AS_Pages::error( __( 'Blotato couldn\'t make this visual.', 'blotato' ) );
		} elseif ( 'insufficient-credits' === $status ) {
			Blotato_AS_Pages::error( __( 'There weren\'t enough Blotato credits to make this visual. Buy credits under Blotato > Account.', 'blotato' ) );
		} elseif ( 'draft' === $status ) {
			echo '<p>' . esc_html__( 'Saved as a draft in Blotato, not made yet.', 'blotato' ) . ' <a href="' . esc_url( 'https://my.blotato.com/videos/' . rawurlencode( $id ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open in Blotato', 'blotato' ) . '</a></p>';
		} elseif ( self::in_progress( $status ) ) {
			self::render_waiting( $url, __( 'Blotato is making the visual. Images take a minute or two; AI videos can take 10 to 15 minutes. You can leave this page and come back.', 'blotato' ) );
		}

		$files = self::visual_files( $item );
		if ( 'done' === $status && ! empty( $files ) ) {
			echo '<div class="blotato-as-visuals">';
			foreach ( $files as $file ) {
				if ( preg_match( '/\.(mp4|mov|webm)(\?|$)/i', $file ) ) {
					echo '<video src="' . esc_url( $file ) . '" controls preload="metadata"></video>';
				} else {
					echo '<a href="' . esc_url( $file ) . '" target="_blank" rel="noopener noreferrer"><img src="' . esc_url( $file ) . '" alt="" loading="lazy" /></a>';
				}
			}
			echo '</div>';
			if ( current_user_can( 'upload_files' ) ) {
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="blotato-as-inline-form">
					<input type="hidden" name="action" value="blotato_as_visual_to_media" />
					<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
					<?php wp_nonce_field( 'blotato_as_visual_to_media_' . $id ); ?>
					<?php submit_button( __( 'Add to Media Library', 'blotato' ), 'primary', 'submit', false ); ?>
				</form>
				<?php
			}
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="blotato-as-inline-form" data-blotato-confirm="<?php esc_attr_e( 'Delete this visual from Blotato? Copies already in your Media Library stay.', 'blotato' ); ?>">
			<input type="hidden" name="action" value="blotato_as_delete_visual" />
			<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
			<?php wp_nonce_field( 'blotato_as_delete_visual_' . $id ); ?>
			<?php submit_button( __( 'Delete from Blotato', 'blotato' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * A finished visual's files: the video, or the images.
	 *
	 * @param array $item Visual.
	 * @return string[]
	 */
	private static function visual_files( $item ) {
		$files = array();
		if ( ! empty( $item['mediaUrl'] ) ) {
			$files[] = (string) $item['mediaUrl'];
		}
		foreach ( isset( $item['imageUrls'] ) && is_array( $item['imageUrls'] ) ? $item['imageUrls'] : array() as $url ) {
			$files[] = (string) $url;
		}
		return array_values( array_unique( $files ) );
	}

	/**
	 * Build a source request from form input.
	 *
	 * @param string $type Source type.
	 * @param string $url  Link.
	 * @param string $text Text.
	 * @return array|WP_Error
	 */
	public static function build_source( $type, $url, $text ) {
		if ( in_array( $type, self::URL_TYPES, true ) ) {
			if ( ! preg_match( '#^https?://#i', $url ) ) {
				return new WP_Error( 'blotato_as_source_url', __( 'Enter the link to get the content from.', 'blotato' ) );
			}
			return array(
				'sourceType' => $type,
				'url'        => $url,
			);
		}
		if ( in_array( $type, self::TEXT_TYPES, true ) ) {
			if ( '' === trim( $text ) ) {
				return new WP_Error( 'blotato_as_source_text', __( 'Enter the text or the question.', 'blotato' ) );
			}
			return array(
				'sourceType' => $type,
				'text'       => $text,
			);
		}
		return new WP_Error( 'blotato_as_source_type', __( 'Choose where the content comes from.', 'blotato' ) );
	}

	/**
	 * Build a visual request from form input.
	 *
	 * @param string $template Template ID.
	 * @param string $prompt   Description.
	 * @param string $title    Title.
	 * @param bool   $brand    Use the brand kit.
	 * @param string $inputs   JSON object, or empty.
	 * @return array|WP_Error
	 */
	public static function build_visual( $template, $prompt, $title, $brand, $inputs ) {
		if ( '' === $template ) {
			return new WP_Error( 'blotato_as_template', __( 'Choose a template.', 'blotato' ) );
		}
		$values = array();
		if ( '' !== trim( $inputs ) ) {
			$values = json_decode( $inputs, true );
			if ( ! is_array( $values ) || ( array() !== $values && wp_is_numeric_array( $values ) ) ) {
				return new WP_Error( 'blotato_as_inputs', __( 'Template inputs must be a JSON object, such as {"textPosition": "bottom"}.', 'blotato' ) );
			}
		}
		if ( '' === trim( $prompt ) && empty( $values ) ) {
			return new WP_Error( 'blotato_as_prompt', __( 'Describe the visual you want.', 'blotato' ) );
		}
		$body = array(
			'templateId' => $template,
			'inputs'     => empty( $values ) ? new stdClass() : $values,
			'render'     => true,
		);
		if ( '' !== trim( $prompt ) ) {
			$body['prompt'] = trim( $prompt );
			if ( $brand ) {
				$body['useBrandKit'] = true;
			}
		}
		if ( '' !== trim( $title ) ) {
			$body['title'] = trim( $title );
		}
		return $body;
	}

	/**
	 * Turn source content into post content: escaped paragraphs.
	 *
	 * @param string $content Plain text.
	 * @return string
	 */
	public static function post_content( $content ) {
		return wp_kses_post( wpautop( esc_html( (string) $content ) ) );
	}

	/**
	 * Copy a finished visual's files into the Media Library.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @param string         $id  Visual ID.
	 * @return int[]|WP_Error Attachment IDs.
	 */
	public static function visual_to_media( $api, $id ) {
		$response = $api->get_visual( $id );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$item = isset( $response['item'] ) && is_array( $response['item'] ) ? $response['item'] : array();
		if ( empty( $item['status'] ) || 'done' !== $item['status'] ) {
			return new WP_Error( 'blotato_as_not_done', __( 'The visual isn\'t finished yet.', 'blotato' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$ids   = array();
		$title = ! empty( $item['title'] ) ? (string) $item['title'] : __( 'Blotato visual', 'blotato' );
		foreach ( self::visual_files( $item ) as $i => $url ) {
			// Only files from Blotato's own storage.
			$host = (string) wp_parse_url( $url, PHP_URL_HOST );
			if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || ! preg_match( '/(^|\.)blotato\.io$/', $host ) ) {
				continue;
			}
			$tmp = download_url( $url, 120 );
			if ( is_wp_error( $tmp ) ) {
				return $tmp;
			}
			$name = sanitize_file_name( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
			$file = array(
				'name'     => '' !== $name ? $name : 'blotato-visual-' . ( $i + 1 ) . '.jpg',
				'tmp_name' => $tmp,
			);
			/* translators: 1: visual title, 2: file number. */
			$attachment = media_handle_sideload( $file, 0, sprintf( __( '%1$s (%2$d)', 'blotato' ), $title, $i + 1 ) );
			if ( is_wp_error( $attachment ) ) {
				wp_delete_file( $tmp );
				return $attachment;
			}
			$ids[] = (int) $attachment;
		}
		if ( empty( $ids ) ) {
			return new WP_Error( 'blotato_as_no_files', __( 'This visual has no files to add.', 'blotato' ) );
		}
		return $ids;
	}

	/**
	 * Create a source.
	 */
	public static function handle_create_source() {
		check_admin_referer( 'blotato_as_create_source' );
		Blotato_AS_Pages::check_capability();

		$page  = Blotato_AS_Pages::url( self::PAGE );
		$type  = Blotato_AS_Pages::field( 'source_type' );
		$url   = isset( $_POST['source_url'] ) ? esc_url_raw( wp_unslash( $_POST['source_url'] ) ) : '';
		$text  = isset( $_POST['source_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['source_text'] ) ) : '';
		$notes = isset( $_POST['instructions'] ) ? sanitize_textarea_field( wp_unslash( $_POST['instructions'] ) ) : '';

		$source = self::build_source( $type, $url, $text );
		if ( is_wp_error( $source ) ) {
			Blotato_AS_Pages::redirect( $page, 'error', $source->get_error_message() );
		}
		$result = Blotato_AS_API::from_settings()->create_source( $source, trim( $notes ) );
		if ( is_wp_error( $result ) || empty( $result['id'] ) ) {
			Blotato_AS_Pages::redirect( $page, 'error', is_wp_error( $result ) ? $result->get_error_message() : __( 'Blotato didn\'t accept the request.', 'blotato' ) );
		}
		$label = isset( $source['url'] ) ? $source['url'] : wp_trim_words( $source['text'], 8, '…' );
		self::remember( self::RECENT_SOURCES, (string) $result['id'], self::source_types()[ $type ] . ': ' . $label );
		Blotato_AS_Pages::redirect( Blotato_AS_Pages::url( self::PAGE, array( 'source' => (string) $result['id'] ) ), 'success', __( 'Sent to Blotato.', 'blotato' ) );
	}

	/**
	 * Create a draft post from a source.
	 */
	public static function handle_source_draft() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_source_draft_' . $id );
		Blotato_AS_Pages::check_capability();
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to create posts.', 'blotato' ), 403 );
		}

		$back   = Blotato_AS_Pages::url( self::PAGE, array( 'source' => $id ) );
		$source = Blotato_AS_API::from_settings()->get_source( $id );
		if ( is_wp_error( $source ) || empty( $source['status'] ) || 'completed' !== $source['status'] ) {
			Blotato_AS_Pages::redirect( $back, 'error', is_wp_error( $source ) ? $source->get_error_message() : __( 'The content isn\'t ready yet.', 'blotato' ) );
		}
		$post_id = wp_insert_post(
			array(
				'post_title'   => sanitize_text_field( ! empty( $source['title'] ) ? (string) $source['title'] : __( 'Draft from Blotato', 'blotato' ) ),
				'post_content' => self::post_content( isset( $source['content'] ) ? $source['content'] : '' ),
				'post_status'  => 'draft',
				'post_type'    => 'post',
				'post_author'  => get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			Blotato_AS_Pages::redirect( $back, 'error', $post_id->get_error_message() );
		}
		wp_safe_redirect( (string) get_edit_post_link( $post_id, 'url' ) );
		exit;
	}

	/**
	 * Create a visual.
	 */
	public static function handle_create_visual() {
		check_admin_referer( 'blotato_as_create_visual' );
		Blotato_AS_Pages::check_capability();

		$page   = Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'visuals' ) );
		$inputs = isset( $_POST['inputs'] ) ? sanitize_textarea_field( wp_unslash( $_POST['inputs'] ) ) : '';
		$prompt = isset( $_POST['prompt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['prompt'] ) ) : '';
		$body   = self::build_visual( Blotato_AS_Pages::field( 'template' ), $prompt, Blotato_AS_Pages::field( 'title' ), isset( $_POST['brand_kit'] ), $inputs );
		if ( is_wp_error( $body ) ) {
			Blotato_AS_Pages::redirect( $page, 'error', $body->get_error_message() );
		}
		$result = Blotato_AS_API::from_settings()->create_visual( $body );
		if ( is_wp_error( $result ) || empty( $result['item']['id'] ) ) {
			Blotato_AS_Pages::redirect( $page, 'error', is_wp_error( $result ) ? $result->get_error_message() : __( 'Blotato didn\'t accept the request.', 'blotato' ) );
		}
		$id    = (string) $result['item']['id'];
		$label = isset( $body['title'] ) ? $body['title'] : wp_trim_words( isset( $body['prompt'] ) ? $body['prompt'] : $body['templateId'], 8, '…' );
		self::remember( self::RECENT_VISUALS, $id, $label );
		Blotato_AS_Pages::redirect(
			Blotato_AS_Pages::url(
				self::PAGE,
				array(
					'tab'    => 'visuals',
					'visual' => $id,
				)
			),
			'success',
			__( 'Blotato started making the visual.', 'blotato' )
		);
	}

	/**
	 * Delete a visual.
	 */
	public static function handle_delete_visual() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_delete_visual_' . $id );
		Blotato_AS_Pages::check_capability();

		$result = Blotato_AS_API::from_settings()->delete_visual( $id );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect(
				Blotato_AS_Pages::url(
					self::PAGE,
					array(
						'tab'    => 'visuals',
						'visual' => $id,
					)
				),
				'error',
				$result->get_error_message()
			);
		}
		self::forget( self::RECENT_VISUALS, $id );
		Blotato_AS_Pages::redirect( Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'visuals' ) ), 'success', __( 'Visual deleted from Blotato.', 'blotato' ) );
	}

	/**
	 * Add a visual's files to the Media Library.
	 */
	public static function handle_visual_to_media() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_visual_to_media_' . $id );
		Blotato_AS_Pages::check_capability();
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'You are not allowed to upload files.', 'blotato' ), 403 );
		}
		$back   = Blotato_AS_Pages::url(
			self::PAGE,
			array(
				'tab'    => 'visuals',
				'visual' => $id,
			)
		);
		$result = self::visual_to_media( Blotato_AS_API::from_settings(), $id );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect( $back, 'error', $result->get_error_message() );
		}
		/* translators: %d: number of files. */
		Blotato_AS_Pages::redirect( $back, 'success', sprintf( _n( 'Added %d file to the Media Library.', 'Added %d files to the Media Library.', count( $result ), 'blotato' ), count( $result ) ), admin_url( 'upload.php' ), __( 'Open Media Library', 'blotato' ) );
	}
}
