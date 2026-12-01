=== 手机号认证与内容审核 ===
Tags: comments, phone, moderation, privacy
Requires at least: 6.6
Tested up to: 7.1.3
Requires PHP: 8.2
Stable tag: 0.3.17
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

阿里云手机号认证、图文内容审核和历史扫描报告。

== Description ==
See README.md for configuration, external services, privacy, limits and local validation.
Real API credentials and activated Alibaba Cloud services are required.
Initially disabled; does not alter existing historical publication states automatically.
External services: Alibaba Cloud PNVS, Content Moderation (Shanghai).
Phone numbers are sent to PNVS; selected content and images to content moderation.

== Installation ==
1. Upload and activate compliance.
2. Enter credentials in the administrator settings page; the phone encryption key is generated automatically.
3. Publish and assign a privacy policy.
4. Configure and enable through the administrator menu after testing. Phone login opens in a dialog; no separate login Page is required.

== Changelog ==

= 0.3.17 =
* The post list, the editor and the review queue no longer look up every image on its own: all images in an article are matched to the media library in one pass, so lists with image-heavy articles load much faster. Review results and fingerprints are unchanged.

= 0.3.16 =
* Uploads by people who may use the media library (and by WP-CLI) are no longer refused: the attachment is stored with its own title and checked afterwards, and a notice in the administration says which uploads need a decision. Uploads by visitors without that permission are still checked before they are stored. Publication checks are unchanged.

= 0.3.15 =
* The block editor shows the publication check live: while the post is checked, then either the published post (no reload needed) or why it stays pending.

= 0.3.14 =
* Publishing from the block editor with legacy meta boxes (ACF, table of contents) works again: the editor's second save right after publishing no longer cancels the publish request, so a clean check publishes the post.

= 0.3.13 =
* A post held for its check is published once the check passes on its current content, also when its featured image was set in a separate write (such as `wp media import --featured_image`) or the rules changed while it waited. A featured image changed on a held post is checked right away.
* Phone sign-in: at most five codes per session per hour; IPv6 clients are limited per /64; requests without the CSRF header are refused cleanly.
* Administration: list columns and review actions check permission on each item; the image preview URL has its own nonce; action notices can no longer be set through the URL.
* Images named in content: every resolved address must be public and the connection is pinned to it, each redirect is checked, images are sized from their headers before decoding, and stored objects over 20 MB are skipped. Private backup and cache directories must be owned by the web user and closed to others.
* Shared code reused across classes, an audit index by object and event (schema 4), and fewer repeated queries.

= 0.3.12 =
* Multi-part images (slices, GIF frames): only labels with a risk count, and a picture finding filtered by the administrator setting takes the level of what remains. Stored reports are reclassified.
* Untranslated label codes are explained with the provider's description.

= 0.3.11 =
* Check images longer than 16384 px as overlapping slices.
* Convert HEIC/HEIF/AVIF photos to JPEG before checking.
* Check animated GIFs frame by frame; ten evenly spaced frames when longer. Reports say how each image was covered.

= 0.3.10 =
* Remove the 待你决定发布 filter; 等待结果 lists unfinished checks only.
* Publish held posts whose latest check passed but whose release was missed (heartbeat and cron fallback).

= 0.3.9 =
* 等待结果 gets a 待你决定发布 filter for clean posts still pending, so its filters add up to the total.

= 0.3.8 =
* Image editor: downscale previews with box averaging, about six times faster on large photos.

= 0.3.7 =
* List each current check in exactly one review view; checks of deleted content become history.
* Remove a handled pending or failed check from 等待结果 and 检查失败; it is listed under 已处理.
* List clean posts that are still pending under 等待结果 until a person publishes them.
* Image editor: list only the flagged images, each with what was found in it; passing the content first shows every listed image.
* Image editor: cache the original per stored version, read its size from the header, and send a JPEG preview encoded once per revision.

= 0.3.6 =
* Do not take code samples such as loadURL(...) for images; report image URLs that answer with an HTML page as dead links.
* Check new accounts and changed public profiles right away; check usernames at native registration.
* Rate-limit registration per client IP and site-wide.
* Apply ignore rules when showing checks still in progress.

= 0.3.5 =
* Read site images served from the OSS static host directly from storage during review, instead of downloading them through the CDN.
* Handle pending and failed checks from the review dialog, and retry a failed check individually.

= 0.3.4 =
* Accept OCR responses for images without text instead of failing them as incomplete.
* Remove the full report export.

= 0.3.3 =
* Review only the flagged images of an article; image text findings now record their image.
* Ignore promotion, advertising and common false positives in administrator text and images; political, sexual, violent, contraband, minor, privacy, religious, profanity and superstition labels still need review.
* Rename the administrator setting to "忽略管理员内容中的引流广告与常见误报".
* Render redaction previews in the browser and add zoom controls to the image editor.

= 0.3.2 =
* Show the image redaction editor immediately while the original image loads.
* Ignore contact/promotion labels in administrator text under the external-link setting.

= 0.3.1 =
* Fix a fatal error on admin pages and admin-ajax requests introduced by the 0.3.0 schema upgrade hook.

= 0.3.0 =
* Republish a published post automatically after a featured-image-only change passes review.
* Process bulk review decisions per item and report partial results.
* Show why a held profile change was not saved instead of reverting it silently.
* Count only verification codes actually sent against SMS limits.
* Throttle phone-only readers individually in the comment flood check.
* Faster queue claiming, dispatcher heartbeats, review lists (indexed generated columns), image fingerprints and a resumable historical scan.

= 0.2.9 =
* Honor administrator promotion exceptions for generic site labels and mixed OCR contact evidence.
* Retain non-promotion risks and the original evidence for reversible policy changes.

= 0.2.8 =
* Use one contextual primary action for image saving and human confirmation.
* Bind confirmation to the saved content version and retain decisions through worker checkpoints and retries.

= 0.2.7 =
* Keep administrator ownership scope when old reports cannot borrow newer content text.

= 0.2.6 =
* Apply administrator URL rules to attachment owners and retained OCR URL evidence.
* Reclassify existing reports under the updated reversible URL policy.

= 0.2.5 =
* Open the first image automatically and navigate with previous/next controls.
* Keep unsaved selections and notes for each image while switching.

= 0.2.4 =
* Handle empty-error-code OSS HEAD 404 responses for missing thumbnail versions.

= 0.2.3 =
* Make the image redaction reason optional in the editor and save handler.

= 0.2.2 =
* Keep a single divider between the embedded image editor and manual review form.

= 0.2.1 =
* Add a page-only select-all checkbox, partial selection state and selected count.
* Skip disabled rows and explicitly reject oversized bulk requests before any changes.

= 0.2.0 =
* Use Compliance throughout plugin identity, paths, admin routes, REST namespace, CLI commands and exports.
* Keep existing review records and phone data while migrating credential wrapping.

= 0.1.46 =
* Move report refresh beside Save Settings at the bottom of the form.
* Queue report updates without processing reports inside the save request; show local feedback and poll progress.

= 0.1.45 =
* Restore normal tab and feedback borders; suppress only the blue focus outline/shadow.

= 0.1.44 =
* Compact the task toolbar and progress controls into one responsive row, with a full-width queue summary.

= 0.1.43 =
* Embed the image editor directly below review reasons, auto-load on opening, and guard review actions during image saves.
* Prefer the human approval/review decision in result summaries; retain original machine evidence in details.
* Open the shared review dialog directly from native comment and post review entries.
* Refresh native AJAX moderation results and preserve core row actions, filtered columns and comment counts.

= 0.1.42 =
Open the image editor directly for image findings. Keep review actions available as a same-level switch and pause table updates while editing images.

= 0.1.41 =
Keep unselected color and alpha pixels intact when compositing blur or mosaic regions, including multiple mixed edits.

= 0.1.40 =
Add Gaussian blur with protected server-rendered previews using the same full-resolution renderer as saved images. Preserve original URLs and OSS synchronization.

= 0.1.39 =
Add an optional administrator-authored external-link exception, based on the real post/comment account. Preserve other risks and refresh historical reports when toggled.

= 0.1.38 =
Add an explicit save-and-refresh control for URL whitelist reports, visible counts, and read-only progress updates without extra cloud requests.

= 0.1.37 =
Move completed human decisions out of actionable issues into a resolved view. Keep temporary bulk holds awaiting review and preserve original evidence.

= 0.1.36 =
Remove visible active-tab borders and focus shadows. Keep active-tab styling and use an underline for keyboard focus.

= 0.1.35 =
Remove administrator banner borders and programmatic-focus outlines while retaining message colors and live announcements.

= 0.1.34 =
Make individual and bulk review reasons optional. Retain action-specific audit records when no note is entered.

= 0.1.33 =
Show field-specific review reasons and matched evidence prominently. Add direct manual approval; expand name editing only for name findings.

= 0.1.32 =
Preview generated nicknames in the open review dialog without writing content. Save and review only after an explicit rename submission.

= 0.1.31 =
Generate a fresh neutral nickname instead of a fixed anonymous name; check the generated name before saving and retain original-name audit evidence.

= 0.1.30 =
Make the name-change reason optional for individual rename and anonymization actions.

= 0.1.29 =
Add a configurable URL allowlist for URL/contact-only findings. Reclassify stored reports without cloud requests, retain original evidence for rule removal, and preserve manual publication decisions.

= 0.1.28 =
Move per-record review actions into the final dedicated table column.

= 0.1.27 =
Add manual solid/pixelated image redaction from review and native media editors. Preserve attachment paths, OSS keys and ACLs; back up privately, roll back failed updates and recheck related content. Report CDN refresh failures separately.


= 0.1.23 =
Exclude commenter/profile website metadata from text moderation while retaining body, nickname and image inspection. Reclassify completed website-only findings without new cloud calls; preserve original evidence and manual dispositions.

= 0.1.22 =
Keep phone dialog text-input borders neutral on focus, without an additional highlight outline or shadow.

= 0.1.21 =
Exempt authenticated site administrators from phone verification when commenting. Retain factual phone-binding status, ordinary-user checks, native admin authentication and content review. Fingerprint frontend assets.

= 0.1.20 =
Separate risk, clean, pending and failed results with independent pagination. Automatically retry recoverable failures with checkpoint retention, bounded backoff and visible retry times.

= 0.1.19 =
Run CLI workers with the canonical site URL to preserve HTTPS/media fingerprints. Resume superseded tasks when their content version becomes current again; retain superseded execution-context records as merged history.

= 0.1.18 =
Add a bounded CLI process pool, shared database worker slots, configurable concurrency and batch interval, and a WordPress cron fallback. Default to three workers and five seconds between batches.

= 0.1.17 =
Exclude WordPress spam comments from scans and enqueueing; cancel pending spam checks without cloud requests and resume review after restoring a comment. Use content-fingerprinted administrator asset filenames for CDN compatibility.

= 0.1.16 =
Add immediate asynchronous operation feedback, automatic task progress refresh, guarded duplicate submissions and clear scan counts. Retain ordinary form fallback.

= 0.1.15 =
Simplify the successful settings-save notice.

= 0.1.14 =
Remove the redundant phone-login explanation row from service settings. Phone login and binding dialogs remain available.

= 0.1.13 =
Rename the plugin and visible service labels to 手机号认证与内容审核. Preserve existing settings, bindings and compatibility identifiers.

= 0.1.12 =
Use an accessible phone login/binding dialog on articles, with fresh uncached authentication sessions. Remove the login Page prerequisite while retaining legacy shortcodes and native account login.

= 0.1.11 =
Render plugin-page notices beneath the title on the server and mark them inline to prevent WordPress JavaScript from moving them after load.

= 0.1.10 =
Remove the unnecessary SMS scheme setting and use the PNVS default scheme for both sending and verification.

= 0.1.9 =
Save validated settings independently. Preserve invalid fields, show accessible inline errors, and check prerequisites separately before activation.

= 0.1.8 =
Integrate review results into native comments, post lists and editors. Preserve manual editorial review; gate explicit publication and scheduled release on current content checks.

= 0.1.7 =
Simplify the login-form phone entry label.

= 0.1.6 =
Removed automatic Alibaba Cloud CDN cache refresh and its settings.
= 0.1.5 =
Configure credentials in the admin UI. Blank secret fields preserve saved values, encrypted credentials never re-display, and existing phone keys are migrated without changing bindings.
= 0.1.4 =
Normalize admin text fields, selects and buttons to a shared control height with explicit input types and responsive sizing.
= 0.1.3 =
Show complete phone numbers to authorized administrators in the binding list and account selector. Encrypted storage and public visibility are unchanged.
= 0.1.2 =
Show content titles, comment excerpts, readable review advice, Chinese activity descriptions and Beijing timestamps. Keep raw evidence in technical details.
= 0.1.1 =
Separate admin tabs with independent pagination, status filters and preserved navigation state.
= 0.1.0 =
Initial locally validated version. No WeChat integration. Live provider testing pending.
