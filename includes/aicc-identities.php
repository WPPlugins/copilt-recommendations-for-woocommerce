<?php
/**
 * The plugin identities that share one set of saved data (data only, no code).
 *
 * The plugin ships under two identities: the private build (its own signed update channel) and the WordPress.org directory build. They are different plugin folders to WordPress,
 * yet they use the same `aicc_*` options, the same store credential and the same connection. Every place that must recognise "another copy of this plugin" (the second-copy
 * notice, the setup guide, uninstall.php, the language-pack lookup) reads this list instead of comparing a name or a folder with a literal, so that the two editions know each other.
 *
 * Each entry is keyed by the plugin slug, which is also the main file name without ".php" and the text domain:
 *   name         the Plugin Name header of that edition
 *   text_domain  the Text Domain header of that edition
 *   main_file    the main plugin file
 *   guarded_from the first version of THIS edition whose uninstall.php knows both editions (an older copy erases the shared data when it is deleted, whatever else is installed):
 *                the WordPress.org edition from its first release 1.1.5, the private edition from 1.1.6 (1.1.5 is reserved for the WordPress.org line)
 *
 * This file is NEVER rewritten by the WordPress.org build (bin/lib/identity_rules.py lists it as an identity file): it must read the same in both packages.
 * A test (tests/wporg/run_identity_conf_tests.py) compares it with release/wporg-identity.conf.
 */
defined( 'ABSPATH' ) || exit; // also defined when WordPress runs uninstall.php

return array(
	'ai-commerce-copilot'                    => array(
		'name'         => 'AI Commerce Copilot',
		'text_domain'  => 'ai-commerce-copilot',
		'main_file'    => 'ai-commerce-copilot.php',
		'guarded_from' => '1.1.6',
	),
	'copilt-recommendations-for-woocommerce' => array(
		'name'         => 'Copilt Recommendations for WooCommerce',
		'text_domain'  => 'copilt-recommendations-for-woocommerce',
		'main_file'    => 'copilt-recommendations-for-woocommerce.php',
		'guarded_from' => '1.1.5',
	),
);
