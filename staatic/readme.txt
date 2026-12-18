=== Staatic - Static Site Generator for WordPress ===
Contributors: staatic
Tags: performance, seo, security, static, speed
Stable tag: 1.16.1
Tested up to: 7.2
Requires at least: 5.0
Requires PHP: 7.1
License: BSD-3-Clause

Use WordPress as your CMS, then publish a fast, lower-exposure static version of your site.

== Description ==

Staatic turns WordPress into a practical static site generator. Keep editing posts, pages, menus, media, and settings in WordPress, then publish a static copy made of HTML, images, CSS, JavaScript, and other assets.

The public site can be served without WordPress, PHP, or a database in the visitor request path. That can improve performance, reduce origin load, and shrink the public attack surface while preserving the familiar WordPress editing workflow.

This is especially useful for a private-origin, public-static setup: WordPress remains available for editors and publication work, while visitors receive prebuilt files from your chosen hosting target.

Staatic includes the publication workflow and deployment methods needed to run a self-hosted static WordPress site.

Features of Staatic include:

* Crawls your WordPress site and builds a static publication from the pages and assets it discovers.
* Publishes from WordPress Admin, with publication status, logs, resource details, and downloadable output.
* Deploys to Local Directory, Amazon S3 or S3-compatible storage, GitHub, Netlify, SFTP, or a zip archive.
* Supports redirects, custom 404 pages, additional URLs and paths, exclude rules, and HTTP headers.
* Includes a WP-CLI command for command-line publication workflows.
* Works with WordPress Multisite, WPML, and HTTP Basic Auth protected WordPress origins.
* Helps separate the public site from WordPress admin, plugin runtime, and database-backed page generation.
* Provides integration hooks and compatibility improvements for common WordPress setups.

Staatic Premium and Staatic Cloud add features such as forms integration, search integration, scheduled publications, change-based publications, and managed static WordPress hosting. The Community edition remains suitable when you want to generate and deploy a static version of a WordPress site yourself.

== Installation ==

Installing Staatic is simple!

### Install from within WordPress

1. Visit the plugins page within your WordPress Admin dashboard and select ‘Add New’;
2. Search for ‘Staatic’;
3. Activate ‘Staatic’ from your Plugins page;
4. Go to ‘After activation’ below.

### Install manually

1. Upload the ‘staatic’ folder to the `/wp-content/plugins/` directory;
2. Activate the ‘Staatic’ plugin through the ‘Plugins’ menu in WordPress;
3. Go to ‘After activation’ below.

### After activation

1. Click on the ‘Staatic’ menu item on the left side navigation menu;
2. On the settings page, provide the relevant Build & Deployment settings;
3. Start publishing to your static site!

== Frequently Asked Questions ==

= How will Staatic improve the performance of my site? =

Staatic crawls your WordPress site like a visitor, starting from the site's front page or configured Custom Origin URL, plus any additional URLs or paths you provide. It captures the generated HTML and related assets, then stores them as a static publication.

When that publication is deployed, visitors receive prebuilt files instead of waiting for WordPress, PHP, plugins, and the database to build each page on demand. This usually improves time to first byte, reduces server load, and gives you a simpler public delivery path.

= Why not use a caching plugin? =

Caching plugins can be useful, but the public request still usually reaches WordPress infrastructure. Cache misses, cache purges, plugin behavior, and origin capacity can still affect visitors.

Staatic changes the architecture: the public site is a deployed set of static files. You can host those files on your own server, object storage, a static hosting provider, or a CDN-backed setup, depending on the deployment method you choose.

= Will the appearance of my site change? =

No, it should not. Staatic publishes the output that WordPress already renders for visitors.

If the static version differs, the cause is usually frontend behavior that depends on server-side requests, invalid HTML, blocked assets, authentication, or plugin/theme output that behaves differently while being crawled. The publication resources and logs can help identify what was captured and what failed.

= How will Staatic improve the security of my site? =

Static delivery reduces the amount of WordPress infrastructure exposed to public visitors. Your public site can be served as files, while WordPress remains the authoring environment behind the publication workflow.

In a private-origin, public-static setup, visitors do not hit `wp-login.php`, plugin PHP code, or database-backed page generation on the public site. This reduces the blast radius of many common WordPress risks, including plugin runtime vulnerabilities, automated login probing, and server-side behavior that only exists while WordPress is serving each request.

You still need to maintain your WordPress origin, themes, plugins, accounts, and deployment credentials. The main security benefit is architectural: fewer dynamic systems are involved in serving anonymous public traffic.

= Is Staatic compatible with all plugins? =

Not entirely. Static sites do not run WordPress, PHP, or database queries for each visitor request. Plugins that depend on server-side processing on the public site may need changes or alternatives.

Common examples include native comments, some search implementations, forms that post back to WordPress, eCommerce flows, membership areas, and plugins that fetch personalized server-side data.

For forms and search, Staatic Premium provides ready-made integrations. For other dynamic features, use a static-compatible service, client-side integration, or a hybrid architecture where needed.

= Will Staatic function on shared or heavily restricted servers? =

Staatic is designed to work on typical WordPress hosting, including many shared hosting environments. The server must be able to write to the configured work directory and make HTTP requests to the WordPress site being published.

Large sites, slow origins, strict firewalls, disabled loopback requests, or very limited PHP execution time can require tuning. The Site Health checks, publication logs, and advanced settings are the best starting points if a publication does not start or takes too long.

= Publishing my large site takes hours or uses a lot of disk space. What can I do? =

By default, the Additional Paths setting adds your whole uploads directory to every publication. That way, files that only scripts load are not missed, but every other upload is published too, including image sizes no page uses and backups that other plugins keep there.

If your pages link to the media they use, remove the uploads directory from Additional Paths under Staatic > Settings > Build, or list only the folders you need. Files your pages reference are still published. With the Local Directory deployment method, you can instead turn on Symlink/Copy Uploads, which skips the uploads directory during publication and links it into the published site (or copies it, on Windows).

On shared hosting, leave enough free disk space for the work directory as well as the published site. If a complete publication needs more time, raise the Publication Time Limit under Staatic > Settings > Advanced.

= Where can I get help? =

If you have any questions or issues, please start with the [documentation](https://staatic.com/wordpress/documentation/) and [FAQ](https://staatic.com/wordpress/faq/).

If you cannot find an answer there, feel free to open a topic on our [Support Forums](https://wordpress.org/support/plugin/staatic/).

For commercial support, Staatic Premium, or Staatic Cloud questions, you can also [contact us](https://staatic.com/wordpress/contact/).

== Screenshots ==

1. Use WordPress as your authoring environment, then publish a static version of the site when you are ready.
2. Monitor running publications and review past publication details, resources, and logs.
3. Configure build, deployment, and advanced publication settings for your site.

== Changelog ==

= 1.16.1 =

Release date: December 18th, 2026.

**Features**

* Adds a REST API endpoint to start a publication from another system.
* Adds WP-CLI commands to list and inspect publications and to show the plugin and migration status.

**Improvements**

* Groups the WP-CLI commands under `wp staatic publication` and `wp staatic migration`; the old names keep working.
* Logs more detail when GitHub refuses a deployment.

**Bug Fixes**

* Checks the host key of the SFTP server before logging in. Thanks to kta1kri for the report.
* Restricts the directories and the Custom Origin URL a site administrator can choose on a multisite network. Thanks to kta1kri for the report.
* Leaves other sites' uploads out of the main site's uploads folder on a multisite network.
* No longer sends the HTTP Authentication login over plain http while crawling an https site. Thanks to kta1kri for the report.
* No longer writes PHP files into a Local Directory target inside WordPress.
* Escapes the site URL on its error page and refuses a Custom Origin URL that cannot be used. Thanks to kta1kri for the report.
* Fixes Excluded URLs not applying to some links to an excluded page. Thanks to temantih for the report.
* Fixes some redirects not forwarding the visitor, and redirects of files such as images and videos being published as an HTML page.
* Fixes deployments to GitHub stopping on a rate limit instead of waiting.

= 1.16.0 =

Release date: December 12th, 2026.

**Improvements**

* Removes PHP 8.4 and 8.5 deprecation notices.
* Renames the `NAMESPACE` constant of the REST endpoint classes to `REST_NAMESPACE` for PHP 8.6.
* Updates the bundled Guzzle and phpseclib libraries.

**Bug Fixes**

* Fixes files being deleted from Amazon S3, SFTP or GitHub when a publication was processed by two background processes at the same time.
* Fixes publications to Amazon S3 failing with an endpoint placeholder such as `%region%`.
* Fixes publications to Amazon S3 failing on PHP 7.1 and on servers without the cURL extension.
* Fixes publications failing on sites with an internationalized (non-ASCII) domain name.
* Fixes publications to SFTP finishing without an error when the server refused the login, a file upload or a file deletion.
* Fixes changed and leftover files staying on the server after an interrupted publication to SFTP.
* Fixes a redirect on Amazon S3 keeping its old target when only the target changed. This needs the `s3:GetObject` permission for the access key; without it, such a redirect keeps its old target and the publication log shows a warning.
* Fixes redirects showing a blank page when deploying to GitHub, SFTP or Zipfile: they are now pages that forward the visitor, as with the Local Directory method.
* Fixes Elementor background videos, subtitle tracks and other full URLs in data attributes not loading when the Enforce lowercase URLs setting is enabled.
* Prevents conflicts with other plugins that bundle the same PHP libraries.
* Keeps function arguments, which can hold parts of credentials, out of the error details in the publication log.
* Restricts the database upgrade error notice and its retry and reset actions to users who can manage Staatic settings or site options. Thanks to kta1kri for the report.

= Earlier releases =

For the changelog of earlier releases, please refer to [the changelog on staatic.com](https://staatic.com/wordpress/changelog/).

== Staatic Premium ==

Staatic Premium supports ongoing development and adds functionality for teams that need more than the Community edition.

Premium features include forms integration, search integration, scheduled publications, change-based publications, additional automation, and Staatic Cloud deployment options.

For more information, visit [Staatic](https://staatic.com/wordpress/).
