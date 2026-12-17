<?php
/**
 * Plugin Name: Gitea
 * Plugin URI: https://github.com/virtuosoft-dev/hcpp-gitea
 * Description: Host self-hosted Gitea Git services on HestiaCP web domains.
 * Author: Virtuosoft/Stephen J. Carnam
 * License AGPL-3.0, for other licensing options contact support@virtuosoft.com
 */

// Register the install and uninstall scripts
global $hcpp;
require_once( dirname(__FILE__) . '/gitea.php' );

$hcpp->register_install_script( dirname(__FILE__) . '/install' );
$hcpp->register_uninstall_script( dirname(__FILE__) . '/uninstall' );
