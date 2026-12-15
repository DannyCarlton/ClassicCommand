=== Script Packages for ClassicPress ===
Contributors: dannycarlton
Tags: classicpress, react, compatibility
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Registers the WordPress JavaScript packages ClassicPress leaves out, so plugin screens built with React draw instead of coming up blank.

== Description ==

ClassicPress has no block editor, so it leaves out the JavaScript packages WordPress built for it: React, wp-element, wp-api-fetch, wp-components, wp-data and others. Some plugins build their own settings or dashboard pages with those packages. WordPress skips a script whose dependencies aren't registered and prints nothing in its place, so on ClassicPress those pages come up as an empty box with no error. Font Awesome's settings page is one.

This plugin registers WordPress's own built copies of those packages, with WordPress's dependencies and versions, and adds the setup WordPress gives some of them (the REST address and the logged-in user's nonce for wp-api-fetch, date and time settings for wp-date and moment).

* Registering loads nothing. A script is only sent to the browser on a page that asks for it, so visitors and pages that don't use these packages are unaffected.
* A handle that is already registered, by ClassicPress, WordPress or another plugin, is left alone. ClassicPress's own wp-hooks, wp-i18n, wp-a11y, wp-dom-ready and wp-url are used as they are. On WordPress the plugin does nothing.
* The packages come in groups that can be switched off under Settings, Script Packages: React base (React, wp-element, wp-api-fetch, lodash and other helpers) and Components (wp-components and its stylesheet, wp-data, wp-compose, wp-date and others; needs React base). Both are on by default. The page also lists which active plugins ask for scripts in each group.
* Scripts made only for the block editor (wp-blocks, wp-block-editor, wp-edit-post and others) are not included: ClassicPress has no block editor for them to run in.

It can't add what the server side of WordPress has and ClassicPress doesn't. A page that calls a REST route ClassicPress lacks will still show an error in that part.

The files are generated from a WordPress release by tools/build-script-packages.php in Classic Command (https://github.com/DannyCarlton/ClassicCommand). This copy is from WordPress 7.2.

== Licenses of the included files ==

* WordPress packages (js/dist, css/dist): GPL-2.0-or-later, from WordPress.
* React, ReactDOM, react-jsx-runtime: MIT, Meta Platforms, Inc. and affiliates.
* lodash: MIT, OpenJS Foundation and other contributors.
* moment: MIT, JS Foundation and other contributors.
* regenerator-runtime: MIT, Meta Platforms, Inc. and affiliates.
* wp-polyfill (core-js): MIT, Denis Pushkarev.

== Changelog ==

= 1.0.0 =
* First version: React base and Components groups from WordPress 7.2, with WordPress's inline setup for wp-api-fetch, wp-data, wp-date, moment and lodash, and Settings, Script Packages.
