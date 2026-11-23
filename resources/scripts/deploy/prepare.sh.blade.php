set -euo pipefail
# Runs as root. Creates the app layout and moves the uploaded .env and deploy key into
# place, readable only by upentra. Their contents are never printed.
# nginx and php-fpm (www-data) must reach the apps; Ubuntu 24.04 creates homes as 750.
chmod 711 /home/upentra
install -d -o upentra -g upentra -m 755 /home/upentra/apps
install -d -o upentra -g upentra -m 755 @sh($appPath) @sh($appPath.'/releases') @sh($appPath.'/shared')
@foreach ($envUploads as $name => $upload)
install -o upentra -g upentra -m 600 @sh($upload) @sh($appPath.'/shared/'.$name)
rm -f @sh($upload)
@endforeach
install -o upentra -g upentra -m 600 @sh($keyUpload) @sh($appPath.'/.deploy_key')
rm -f @sh($keyUpload)
