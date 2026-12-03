<?php

namespace PT\MustUse\Package;

use WP_Error;
use WP_REST_Request;

class Flickr
{

	public function run()
	{
		add_shortcode('pt_flickr', [$this, 'shortcode']);
		add_action('save_post', [$this, 'clearTransients'], 10, 2);
		add_action('rest_api_init', [$this, 'registerRestRoute']);
		add_action('admin_menu', [$this, 'addToolsPage']);

		if (defined('WP_CLI') && WP_CLI) {
			\WP_CLI::add_command('mhm flickr', new \PT\MustUse\CLI\FlickrShortcodes($this));
		}
	}

	public function addToolsPage()
	{
		$hook_suffix = add_management_page(
			'Convert Flickr shortcodes',
			'Flickr shortcodes',
			'edit_others_posts',
			'pt-flickr-convert',
			[$this, 'renderToolsPage']
		);

		if ($hook_suffix) {
			add_action("admin_print_scripts-{$hook_suffix}", [$this, 'enqueueToolsScript']);
		}
	}

	public function enqueueToolsScript()
	{
		$relative_path = 'assets/dist/scripts/flickr-bulk.js';
		$script_path = pt_must_use_get_instance()->path . $relative_path;

		if (!file_exists($script_path)) {
			return;
		}

		$asset_path = pt_must_use_get_instance()->path . 'assets/dist/scripts/flickr-bulk.asset.php';
		$asset = file_exists($asset_path)
			? require $asset_path
			: ['dependencies' => [], 'version' => filemtime($script_path)];

		wp_enqueue_script('pt-must-use-flickr-bulk', pt_must_use_get_instance()->url . $relative_path, $asset['dependencies'], $asset['version'], true);
		wp_localize_script('pt-must-use-flickr-bulk', 'ptFlickrBulkConfig', [
			'endpoint' => esc_url_raw(rest_url('mhm/v1/flickr/convert')),
			'nonce' => wp_create_nonce('wp_rest'),
		]);
	}

	/**
	 * Every [pt_flickr] shortcode in posts which aren't revisions or in the bin,
	 * with whether it can be converted to an image block automatically.
	 *
	 * @param int[] $post_ids Only look in these posts. All posts if empty.
	 * @param bool $check_capability Leave out posts the current user can't edit.
	 *                               WP-CLI runs without a user, so it passes false.
	 */
	public function findShortcodes(array $post_ids = [], $check_capability = true)
	{
		global $wpdb;

		$posts = $wpdb->get_results($wpdb->prepare(
			"SELECT ID, post_title, post_status, post_content FROM {$wpdb->posts}
			WHERE post_content LIKE %s
			AND post_type NOT IN ('revision', 'oembed_cache', 'customize_changeset')
			AND post_status NOT IN ('trash', 'auto-draft', 'inherit')
			ORDER BY post_date DESC",
			'%' . $wpdb->esc_like('[pt_flickr') . '%'
		));

		if ($post_ids) {
			$post_ids = array_map('intval', $post_ids);
			$posts = array_filter($posts, fn($post) => in_array((int) $post->ID, $post_ids, true));
		}

		$shortcode_pattern = '/' . get_shortcode_regex(['pt_flickr']) . '/';
		$rows = [];

		foreach ($posts as $post) {
			if ($check_capability && !current_user_can('edit_post', $post->ID)) {
				continue;
			}

			preg_match_all($shortcode_pattern, $post->post_content, $matches, PREG_SET_ORDER);

			if (empty($matches)) {
				continue;
			}

			$blocks = parse_blocks($post->post_content);
			$post_has_blocks = has_blocks($post->post_content);

			foreach ($matches as $match) {
				// Skip escaped shortcodes like [[pt_flickr]].
				if ($match[1] === '[' && $match[6] === ']') {
					continue;
				}

				$atts = $this->normaliseAtts(shortcode_parse_atts($match[3]) ?: []);

				if (!$post_has_blocks) {
					$status = 'classic';
				} elseif (!$atts['id']) {
					$status = 'tags';
				} elseif (!preg_match('/^[A-Za-z0-9_-]+$/', (string) $atts['id'])) {
					$status = 'invalid';
				} elseif (!$this->hasStandaloneShortcodeBlock($blocks, $atts)) {
					$status = 'not_standalone';
				} else {
					$status = 'ready';
				}

				$rows[] = [
					'post' => $post,
					'shortcode' => $match[0],
					'atts' => $atts,
					'status' => $status,
				];
			}
		}

		return $rows;
	}

	public function renderToolsPage()
	{
		$rows = $this->findShortcodes();
		$ready_count = count(array_filter($rows, fn($row) => $row['status'] === 'ready'));
		$post_count = count(array_unique(array_map(fn($row) => $row['post']->ID, $rows)));
		$status_labels = [
			'ready' => 'Ready',
			'classic' => 'Post has no blocks yet: skipped',
			'not_standalone' => 'Not in a block of its own: convert by hand',
			'tags' => 'Tag list: not converted',
			'invalid' => 'Image ID is not valid: skipped',
		];
?>
		<div class="wrap">
			<h1>Convert Flickr shortcodes</h1>
			<p>
				Replaces each <code>[pt_flickr]</code> shortcode with an image block, adding the image to the media library
				if it isn't there already. Only shortcodes which are in a block of their own can be converted here.
				Shortcodes in posts which don't contain any blocks yet, and shortcodes with an invalid image ID, are skipped.
			</p>
			<p>
				<?php printf(
					'%1$d shortcodes in %2$d posts. %3$d can be converted.',
					count($rows),
					$post_count,
					$ready_count
				); ?>
			</p>

			<?php if ($ready_count) { ?>
				<p>
					<button type="button" class="button button-primary" data-pt-flickr-bulk-start disabled>Convert selected shortcodes</button>
					<button type="button" class="button" data-pt-flickr-bulk-stop hidden>Stop</button>
					<span data-pt-flickr-bulk-progress aria-live="polite"></span>
				</p>
			<?php } ?>

			<?php if ($rows) { ?>
				<table class="wp-list-table widefat striped">
					<thead>
						<tr>
							<td class="manage-column check-column">
								<?php if ($ready_count) { ?>
									<input type="checkbox" id="pt-flickr-bulk-select-all" data-pt-flickr-bulk-select-all>
									<label for="pt-flickr-bulk-select-all" class="screen-reader-text">Select all ready shortcodes</label>
								<?php } ?>
							</td>
							<th scope="col">Post</th>
							<th scope="col">Shortcode</th>
							<th scope="col">Status</th>
							<th scope="col" style="width: 160px">Preview</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($rows as $index => $row) {
							$post = $row['post'];
							$title = $post->post_title !== '' ? $post->post_title : '(no title)';
							$checkbox_id = "pt-flickr-bulk-{$index}";
						?>
							<tr
								<?php if ($row['status'] === 'ready') { ?>
									data-pt-flickr-bulk-row
									data-post-id="<?php echo (int) $post->ID; ?>"
									data-attributes="<?php echo esc_attr(wp_json_encode($row['atts'])); ?>"
								<?php } ?>>
								<th scope="row" class="check-column">
									<?php if ($row['status'] === 'ready') { ?>
										<input type="checkbox" id="<?php echo esc_attr($checkbox_id); ?>" data-pt-flickr-bulk-select>
										<label for="<?php echo esc_attr($checkbox_id); ?>" class="screen-reader-text">
											<?php echo esc_html(sprintf('Select %1$s in “%2$s”', $row['shortcode'], $title)); ?>
										</label>
									<?php } ?>
								</th>
								<td>
									<a href="<?php echo esc_url(get_edit_post_link($post->ID)); ?>"><?php echo esc_html($title); ?></a>
									<?php if ($post->post_status !== 'publish') { ?>
										— <?php echo esc_html($post->post_status); ?>
									<?php } ?>
									<br><a href="<?php echo esc_url(get_permalink($post->ID)); ?>">View</a>
								</td>
								<td><code><?php echo esc_html($row['shortcode']); ?></code></td>
								<td data-pt-flickr-bulk-status><?php echo esc_html($status_labels[$row['status']]); ?></td>
								<td data-pt-flickr-bulk-preview></td>
							</tr>
						<?php } ?>
					</tbody>
				</table>
			<?php } else { ?>
				<p>No posts contain the shortcode.</p>
			<?php } ?>
		</div>
<?php
	}

	private function normaliseAtts($atts)
	{
		return shortcode_atts(array(
			'id' => '',
			'size' => 'medium',
			'align' => '',
			'caption' => '',
			'title' => '',
			'label' => '',
			'tags' => '',
			'number' => null,
		), $atts);
	}

	private function transientKey(array $atts)
	{
		return 'pt_flickr_v2_' . md5(json_encode($atts));
	}

	public function registerRestRoute()
	{
		register_rest_route('mhm/v1', '/flickr/convert', [
			'methods' => 'POST',
			'callback' => [$this, 'restConvertShortcode'],
			'permission_callback' => function (WP_REST_Request $request) {
				$post_id = absint($request->get_param('post_id'));

				return $post_id
					&& current_user_can('edit_post', $post_id)
					&& current_user_can('upload_files');
			},
		]);
	}

	/**
	 * Return the ID of an existing media library entry for this file, if any,
	 * so that converting the same image twice doesn't create a duplicate.
	 */
	private function findAttachmentForFile($file_path)
	{
		$attachment_ids = get_posts([
			'post_type' => 'attachment',
			'post_status' => 'inherit',
			'numberposts' => 1,
			'fields' => 'ids',
			'meta_key' => '_wp_attached_file',
			'meta_value' => _wp_relative_upload_path($file_path),
		]);

		return $attachment_ids ? (int) $attachment_ids[0] : 0;
	}

	private function findImagePath($filename)
	{
		$upload_dir = wp_upload_dir();
		$directory = $upload_dir['basedir'];

		if (!is_dir($directory)) {
			return false;
		}

		$filename = trim((string) $filename);

		// The name goes into a glob pattern, so it mustn't contain wildcards.
		if (!preg_match('/^[A-Za-z0-9_-]+$/', $filename)) {
			return false;
		}

		// Walking the whole uploads folder (over 250,000 files) takes longer
		// than PHP's time limit. The Flickr images are all in folders like
		// flickr/2068/ or 2019/01/, so only look up to two folders deep.
		$candidates = glob("{$directory}/{,*/,*/*/}{$filename}*", GLOB_BRACE) ?: [];
		$filepaths = [];

		foreach ($candidates as $candidate) {
			$basename = basename($candidate);

			if (
				!is_file($candidate)
				|| !preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $basename)
				|| preg_match('/[0-9]+x[0-9]+/i', $basename)
			) {
				continue;
			}

			$image_size = getimagesize($candidate);

			if ($image_size) {
				$filepaths["w{$image_size[0]}"] = $candidate;
			}
		}

		if (empty($filepaths)) {
			return false;
		}

		ksort($filepaths);

		return array_values($filepaths)[0];
	}

	/**
	 * Delete the cached HTML of every pt_flickr shortcode in the saved post.
	 */
	public function clearTransients($post_id, $post)
	{
		if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id) || empty($post->post_content)) {
			return;
		}

		if (!has_shortcode($post->post_content, 'pt_flickr')) {
			return;
		}

		preg_match_all('/' . get_shortcode_regex(['pt_flickr']) . '/', $post->post_content, $matches, PREG_SET_ORDER);

		foreach ($matches as $match) {
			$atts = $this->normaliseAtts(shortcode_parse_atts($match[3]));

			if ((int) $atts['id']) {
				delete_transient($this->transientKey($atts));
			}
		}
	}

	public function shortcode($atts)
	{

		$atts = $this->normaliseAtts($atts);

		if ((int) $atts['id']) {

			$transient_key = $this->transientKey($atts);

			$html = get_transient($transient_key);

			if (!empty($html) && (!is_user_logged_in() || !is_admin())) {
				return $html;
			}

			$file_path = $this->findImagePath($atts['id']);

			if (!$file_path) {
				return PHP_EOL . "<!-- pt_flickr: No matching file found for the ID {$atts['id']} -->" . PHP_EOL;
			}

			$upload_dir = wp_upload_dir();
			$file_url = str_replace($upload_dir['basedir'], $upload_dir['baseurl'], $file_path);

			$align = !empty($atts['align'] ?? '') ? ' align' . sanitize_html_class($atts['align']) : '';

			$html = sprintf(
				'<figure class="pt_flickr__figure%1$s"><img class="pt_flickr__image" src="%2$s" alt="%3$s" />%4$s</figure>',
				$align,
				esc_url($file_url),
				esc_attr($atts['caption'] ?? ''),
				!empty($atts['caption'] ?? '') ? '<figcaption class="pt_flickr__caption">' . esc_html($atts['caption']) . '</figcaption>' : ''
			);

			// Only reached when a matching file was found. Same key as the lookup above.
			set_transient($transient_key, $html, YEAR_IN_SECONDS);

			return $html;

			// $posts = get_posts([
			// 	'post_type' => ['post', 'photo'],
			// 	'name'        => (int)$atts['id'],
			// 	'post_status' => 'publish',
			// 	'numberposts' => 1
			// ]);

			// if (count($posts) !== 1) {
			// 	return;
			// }


			// $thumbnail_id = get_post_thumbnail_id($posts[0]->ID);

			// if (!$thumbnail_id) {
			// 	return;
			// }

			// $image = wp_get_attachment_image($thumbnail_id, $atts['size']);
			// $caption = !empty($atts['caption']) ? $atts['caption'] : wp_get_attachment_caption($thumbnail_id);
			// if (empty($caption)) {
			// 	$caption = $atts['title'];
			// }

			// if (!empty($caption)) {
			// 	return sprintf(
			// 		'<figure id="attachment_%1$s" class="wp-caption alignnone">%2$s<figcaption class="wp-caption-text">%3$s</figcaption></figure>',
			// 		$thumbnail_id,
			// 		'<a href="' . get_permalink($posts[0]->ID) . '">' . $image . '</a>',
			// 		$caption
			// 	);
			// } else {
			// 	return sprintf(
			// 		'<figure id="attachment_%1$s" class="wp-caption alignnone">%2$s</figure>',
			// 		$thumbnail_id,
			// 		'<a href="' . get_permalink($posts[0]->ID) . '">' . $image . '</a>'
			// 	);
			// }
		} elseif (!empty($atts['tags'] ?? '')) {


			$tags = explode(',', $atts['tags']);
			$tax_query = [];

			foreach ($tags as $tag) {
				$tax_query[] = [
					'taxonomy' => 'post_tag',
					'field' => 'slug',
					'terms' => [trim($tag)],
				];
			}

			if (count($tax_query) > 1) {
				$tax_query['relation'] = 'AND';
			}

			if (!($atts['number'] ?? null)) {
				$atts['number'] = -1;
			}

			$post_ids = get_posts([
				'post_type' => ['post', 'photo'],
				'post_status' => 'publish',
				'numberposts' => $atts['number'],
				'orderby' => 'modified',
				'order' => 'DESC',
				'fields' => 'ids',
				'meta_query' => [
					[
						'key' => '_thumbnail_id',
						'compare' => 'IS NOT EMPTY',
					]
				],
				'tax_query' => [
					[
						'taxonomy' => 'post_tag',
						'field' => 'slug',
						'terms' => $tags,
					]
				]
			]);

			if (count($post_ids) < 1) {
				return '';
			}

			ob_start();
			get_template_part('partials/grid500', false, ['post_ids' => $post_ids]);
			$html = ob_get_contents();
			ob_end_clean();

			return $html;
		}
	}

	public function restConvertShortcode(WP_REST_Request $request)
	{
		$post_id = absint($request->get_param('post_id'));
		$attributes = $request->get_param('attributes');

		if (
			!$post_id
			|| !is_array($attributes)
			|| !isset($attributes['id'])
			|| !is_scalar($attributes['id'])
		) {
			return new WP_Error('invalid_flickr_request', 'A post and shortcode attributes are required.', ['status' => 400]);
		}

		$atts = $this->normaliseAtts($attributes);

		foreach ($atts as $attribute) {
			if (!is_scalar($attribute) && $attribute !== null) {
				return new WP_Error('invalid_flickr_request', 'Shortcode attributes must be scalar values.', ['status' => 400]);
			}
		}

		$result = $this->convertShortcode($post_id, $atts);

		if (is_wp_error($result)) {
			return $result;
		}

		return rest_ensure_response([
			'attachment_id' => $result['attachment_id'],
			'thumbnail_url' => wp_get_attachment_image_url($result['attachment_id'], 'thumbnail') ?: $result['image_url'],
		]);
	}

	/**
	 * Replace one [pt_flickr] shortcode in a post with an image block, adding
	 * the image to the media library unless it's already there.
	 *
	 * With $dry_run, every check is made but nothing is saved.
	 *
	 * @return array|WP_Error What was done (or would be done), or why it can't be.
	 */
	public function convertShortcode($post_id, array $atts, $dry_run = false)
	{
		$atts = $this->normaliseAtts($atts);
		$atts['id'] = (string) $atts['id'];

		// Invalid IDs are skipped, not tidied up: the shortcode must be fixed by hand.
		if (!preg_match('/^[A-Za-z0-9_-]+$/', $atts['id'])) {
			return new WP_Error('invalid_flickr_id', 'The shortcode image ID is invalid.', ['status' => 400]);
		}

		$post = get_post($post_id);

		if (!$post || !has_shortcode($post->post_content, 'pt_flickr')) {
			return new WP_Error('flickr_shortcode_not_found', 'The post no longer contains this shortcode.', ['status' => 404]);
		}

		if (!has_blocks($post->post_content)) {
			return new WP_Error('flickr_post_has_no_blocks', 'The post has no blocks yet, so its shortcodes are skipped.', ['status' => 400]);
		}

		if (!$this->hasStandaloneShortcodeBlock(parse_blocks($post->post_content), $atts)) {
			return new WP_Error('flickr_shortcode_block_not_found', 'The matching shortcode must be in a standalone block.', ['status' => 400]);
		}

		$file_path = $this->findImagePath($atts['id']);

		if (!$file_path) {
			return new WP_Error('flickr_image_not_found', 'No matching image file was found.', ['status' => 404]);
		}

		$filetype = wp_check_filetype(basename($file_path));

		if (empty($filetype['type'])) {
			return new WP_Error('flickr_image_type_invalid', 'The image file type is not supported.', ['status' => 400]);
		}

		$attachment_id = $this->findAttachmentForFile($file_path);
		$attachment_created = !$attachment_id;

		if ($dry_run) {
			$upload_dir = wp_upload_dir();
			$image_url = $attachment_id
				? wp_get_attachment_url($attachment_id)
				: str_replace($upload_dir['basedir'], $upload_dir['baseurl'], $file_path);

			// Check that the shortcode can be replaced, without saving anything.
			$image_block = $this->createImageBlock($attachment_id, $image_url, $atts);
			$updated_content = $this->replaceShortcodeBlock($post->post_content, $atts, $image_block);

			if (is_wp_error($updated_content)) {
				return $updated_content;
			}

			return [
				'attachment_id' => $attachment_id ?: null,
				'attachment_created' => $attachment_created,
				'file_path' => $file_path,
				'image_url' => $image_url,
				'caption' => $this->captionText($atts),
				'align' => $this->alignment($atts),
			];
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';

		if ($attachment_created) {
			$attachment_id = wp_insert_attachment([
				'post_mime_type' => $filetype['type'],
				'post_title' => sanitize_text_field($atts['title'] ?: pathinfo($file_path, PATHINFO_FILENAME)),
				'post_content' => sanitize_text_field($atts['caption']),
				'post_excerpt' => sanitize_text_field($this->captionText($atts)),
				'post_status' => 'inherit',
			], $file_path, $post_id, true);

			if (is_wp_error($attachment_id)) {
				return $attachment_id;
			}

			// wp_generate_attachment_metadata() also saves the metadata, so
			// there is no need to call wp_update_attachment_metadata() after it.
			$metadata = wp_generate_attachment_metadata($attachment_id, $file_path);

			if (!is_array($metadata) || empty($metadata)) {
				wp_delete_attachment($attachment_id, true);
				return new WP_Error('flickr_attachment_metadata_failed', 'The media library entry could not be generated.', ['status' => 500]);
			}
		}

		$image_url = wp_get_attachment_url($attachment_id);

		if (!$image_url) {
			return new WP_Error('flickr_attachment_url_missing', 'The media library entry has no image URL.', ['status' => 500]);
		}

		$image_block = $this->createImageBlock($attachment_id, $image_url, $atts);
		$updated_content = $this->replaceShortcodeBlock($post->post_content, $atts, $image_block);

		if (is_wp_error($updated_content)) {
			return $updated_content;
		}

		$updated_post_id = wp_update_post([
			'ID' => $post_id,
			'post_content' => $updated_content,
		], true);

		if (is_wp_error($updated_post_id)) {
			return $updated_post_id;
		}

		return [
			'attachment_id' => $attachment_id,
			'attachment_created' => $attachment_created,
			'file_path' => $file_path,
			'image_url' => $image_url,
			'caption' => $this->captionText($atts),
			'align' => $this->alignment($atts),
		];
	}

	/**
	 * The text to show under the image: the shortcode's caption, label or
	 * title, whichever is the first to be set.
	 */
	private function captionText(array $atts)
	{
		foreach (['caption', 'label', 'title'] as $key) {
			$text = trim(wp_strip_all_tags((string) ($atts[$key] ?? '')));

			if ($text !== '') {
				return $text;
			}
		}

		return '';
	}

	/**
	 * The shortcode's align attribute as an image block alignment, or an
	 * empty string if it isn't one.
	 */
	private function alignment(array $atts)
	{
		$align = strtolower(trim((string) ($atts['align'] ?? '')));

		if ($align === 'centre') {
			$align = 'center';
		}

		return in_array($align, ['left', 'center', 'right', 'wide', 'full'], true) ? $align : '';
	}

	private function createImageBlock($attachment_id, $image_url, array $atts)
	{
		$caption_text = $this->captionText($atts);
		$align = $this->alignment($atts);
		$figure_class = 'wp-block-image';

		if ($align) {
			$figure_class .= ' align' . $align;
		}

		$figure_class .= ' size-full';
		$caption = $caption_text !== ''
			? '<figcaption class="wp-element-caption">' . esc_html($caption_text) . '</figcaption>'
			: '';
		$html = sprintf(
			'<figure class="%1$s"><a href="%2$s"><img src="%2$s" alt="%3$s" class="wp-image-%4$d"/></a>%5$s</figure>',
			$figure_class,
			esc_url($image_url),
			esc_attr($caption_text),
			$attachment_id,
			$caption
		);
		$attributes = [
			'id' => (int) $attachment_id,
			'sizeSlug' => 'full',
			'linkDestination' => 'media',
			'href' => esc_url($image_url),
			'alt' => $caption_text,
		];

		if ($align) {
			$attributes['align'] = $align;
		}

		$image_block = [
			'blockName' => 'core/image',
			'attrs' => $attributes,
			'innerBlocks' => [],
			'innerHTML' => $html,
			'innerContent' => [$html],
		];

		if (!in_array($align, ['left', 'right'], true)) {
			return $image_block;
		}

		// Wrap a floated image in a group so that it floats within the
		// content width rather than out at the edge of the page.
		return [
			'blockName' => 'core/group',
			'attrs' => ['layout' => ['type' => 'constrained']],
			'innerBlocks' => [$image_block],
			'innerHTML' => '<div class="wp-block-group"></div>',
			'innerContent' => ['<div class="wp-block-group">', null, '</div>'],
		];
	}

	private function replaceShortcodeBlock($content, array $atts, array $image_block)
	{
		$blocks = parse_blocks($content);
		$replaced = false;
		$blocks = $this->replaceShortcodeInBlocks($blocks, $atts, $image_block, $replaced);

		if (!$replaced) {
			return new WP_Error('flickr_shortcode_block_not_found', 'The matching shortcode must be in a standalone block.', ['status' => 400]);
		}

		return serialize_blocks($blocks);
	}

	private function hasStandaloneShortcodeBlock(array $blocks, array $atts)
	{
		foreach ($blocks as $block) {
			if (isset($block['innerHTML']) && $this->isStandaloneShortcodeBlock($block, $atts)) {
				return true;
			}

			if (!empty($block['innerBlocks']) && $this->hasStandaloneShortcodeBlock($block['innerBlocks'], $atts)) {
				return true;
			}
		}

		return false;
	}

	private function replaceShortcodeInBlocks(array $blocks, array $atts, array $image_block, &$replaced)
	{
		foreach ($blocks as &$block) {
			if ($replaced) {
				break;
			}

			if (!empty($block['innerBlocks'])) {
				$block['innerBlocks'] = $this->replaceShortcodeInBlocks($block['innerBlocks'], $atts, $image_block, $replaced);
			}

			if ($replaced || !isset($block['innerHTML']) || !$this->isStandaloneShortcodeBlock($block, $atts)) {
				continue;
			}

			$block = $image_block;
			$replaced = true;
		}

		unset($block);

		return $blocks;
	}

	private function isStandaloneShortcodeBlock(array $block, array $atts)
	{
		$shortcode_pattern = '/' . get_shortcode_regex(['pt_flickr']) . '/';

		if (!preg_match_all($shortcode_pattern, $block['innerHTML'], $matches, PREG_SET_ORDER) || count($matches) !== 1) {
			return false;
		}

		$candidate_atts = $this->normaliseAtts(shortcode_parse_atts($matches[0][3]) ?: []);

		if ($candidate_atts !== $atts) {
			return false;
		}

		$remainder = trim(str_replace($matches[0][0], '', $block['innerHTML']));

		return trim(strip_tags($remainder)) === '';
	}
}
