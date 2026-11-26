Playwright (Python) browser tests. They expect the app at http://127.0.0.1:8088 (APP_ENV=local, seeded DB, BASE_PATH empty)
and import helpers from ui_test.py (= toolbar_geometry.py: copy/rename it to /tmp/ui_test.py or adjust sys.path).
They serve Bootstrap/Font Awesome from a local npm install via request routing (CDN_DIR in route()); change that if your machine can reach the CDNs.
