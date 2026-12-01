#!/usr/bin/env bash
# Local development without Apache (Mac / Linux).
# Starts Kantina with PHP's built-in server on http://localhost:8000
#   student app  /     store console  /seller/login.html     admin pages  /admin/
#
# MySQL settings come from environment variables (defaults: 127.0.0.1:3306, root, no password):
#   DB_PORT=3310 ./dev.sh
#
# Windows / XAMPP Apache users don't need this — see README → Local setup.
set -e
cd "$(dirname "$0")"

export KANTINA_URL="http://localhost:8000"

echo ""
echo "  Kantina student app   http://localhost:8000/"
echo "  Kantina store console http://localhost:8000/seller/login.html"
echo "  Kantina admin pages   http://localhost:8000/admin/   (ERP: stock, sales, reports · CRM: customers, feedback)"
echo "  Press Ctrl+C to stop."
echo ""
exec php -S localhost:8000 -t kantina tools/dev-router.php
