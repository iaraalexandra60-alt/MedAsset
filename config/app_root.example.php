<?php

/*
 * Example of app_root.php for a server installation.
 *
 * On the server, copy this file to the public folder of the application
 * (next to index.php, for example ~/public_html/medasset/app_root.php)
 * and return the absolute path of the private application folder, which
 * must be outside public_html. The path is not a secret, but the file is
 * not committed because it depends on the server account.
 *
 * Not used locally: without app_root.php, index.php uses the project folder.
 */

return '/home/your-user/medasset_app';
