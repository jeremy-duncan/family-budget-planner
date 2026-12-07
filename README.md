# Family Budget Planner

Web application for entering a household budget (for example "Duncan Family Budget"), editing it, and modeling what-if scenarios such as income increases or expense increases. Scenarios are saved in PostgreSQL and graphed month by month.

Target platform: Ubuntu 26.04 LTS, Apache 2.4 with PHP, PostgreSQL 18, and post-quantum TLS (ML-KEM hybrid key exchange, ML-DSA certificates) through OpenSSL 3.5.

Installation and TLS documentation are in progress.

## Layout

- `app/public/` web root (PHP pages, CSS, JS, bundled Chart.js)
- `app/lib/` application code (database, projection engine, .xlsx importer)
- `app/bin/` command line tools (create users)
- `sql/schema.sql` database schema
