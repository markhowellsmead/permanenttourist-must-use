<?php

namespace PT\MustUse\Package;

use WP_Post;

/**
 * Refuses to delete an attachment which is still used in a post, page,
 * template or other content, or as a featured image.
 *
 * WP/LR Sync deletes an attachment (files and database record) as soon as
 * the photo leaves its last synced Lightroom collection, e.g. a rolling
 * “Recent” collection, without checking whether a post embeds the image.
 * The check runs in core's wp_delete_attachment(), so it covers every
 * route: WP/LR Sync, the Media Library, REST and WP-CLI.
 *
 * To delete a used attachment on purpose, remove it from the content first,
 * or bypass the check with the pt_must_use/protect_used_media filter.
 *
 * @author Mark Howells-Mead <mark@sayhello.ch>
 */
class ProtectUsedMedia
{
	public function run()
	{
		add_filter('pre_delete_attachment', [$this, 'preventDeletion'], 10, 2);
	}

	/**
	 * @param WP_Post|false|null $delete Short-circuit value from earlier filters.
	 * @param WP_Post            $post   The attachment about to be deleted.
	 * @return WP_Post|false|null False prevents the deletion.
	 */
	public function preventDeletion($delete, $post)
	{
		if ($delete !== null || ! $post instanceof WP_Post) {
			return $delete;
		}

		$used_in = $this->usedIn((int) $post->ID);

		if (! (bool) apply_filters('pt_must_use/protect_used_media', ! empty($used_in), $post, $used_in)) {
			return $delete;
		}

		error_log(sprintf(
			'ProtectUsedMedia: refused to delete attachment %1$d (%2$s), still used in post(s) %3$s.',
			$post->ID,
			(string) get_post_meta($post->ID, '_wp_attached_file', true),
			implode(', ', $used_in)
		));

		return false;
	}

	/**
	 * IDs of the posts (any type and status except revisions, trash and
	 * auto-drafts) which reference the attachment.
	 *
	 * @return int[]
	 */
	private function usedIn(int $attachment_id): array
	{
		global $wpdb;

		$statuses = "p.post_status NOT IN ('trash', 'inherit', 'auto-draft')";
		$types = "p.post_type NOT IN ('attachment', 'revision')";

		// Image, cover, media & text blocks etc.: class="wp-image-123",
		// "id":123 / "mediaId":123 in the block delimiter, gallery "ids":[…].
		$patterns = [
			'%wp-image-' . $attachment_id . '"%',
			'%wp-image-' . $attachment_id . ' %',
			'%"id":' . $attachment_id . ',%',
			'%"id":' . $attachment_id . '}%',
			'%"mediaId":' . $attachment_id . ',%',
			'%"mediaId":' . $attachment_id . '}%',
			'%"ids":[%' . $attachment_id . '%]%',
		];

		// The file itself, in any size: uploads/2026/05/name.jpg, name-1280x1280.webp …
		$file = (string) get_post_meta($attachment_id, '_wp_attached_file', true);

		if ($file !== '') {
			$stem = preg_replace('/\.[^.\/]+$/', '', $file);
			$stem = $wpdb->esc_like($stem);
			$patterns[] = '%/' . $stem . '.%';
			$patterns[] = '%/' . $stem . '-%';
		}

		$where = implode(' OR ', array_fill(0, count($patterns), 'p.post_content LIKE %s'));

		$ids = $wpdb->get_col($wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p WHERE {$types} AND {$statuses} AND ({$where}) LIMIT 20",
			...$patterns
		));

		// The "ids":[…] pattern can match other numbers containing the ID, so
		// confirm gallery matches properly.
		$ids = array_filter($ids, function ($id) use ($attachment_id, $file) {
			$content = (string) get_post_field('post_content', (int) $id);

			if (preg_match('/wp-image-' . $attachment_id . '\b|"(?:id|mediaId)":' . $attachment_id . '\b/', $content)) {
				return true;
			}

			if ($file !== '' && str_contains($content, '/' . preg_replace('/\.[^.\/]+$/', '', $file))) {
				return true;
			}

			return (bool) preg_match('/"ids":\[[^\]]*\b' . $attachment_id . '\b[^\]]*\]/', $content);
		});

		$featured = $wpdb->get_col($wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->postmeta} m
			INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
			WHERE m.meta_key = '_thumbnail_id' AND m.meta_value = %s AND {$types} AND {$statuses}
			LIMIT 20",
			(string) $attachment_id
		));

		return array_values(array_unique(array_map('intval', array_merge($ids, $featured))));
	}
}
