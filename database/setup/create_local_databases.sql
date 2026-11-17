-- MedAsset local database setup.
--
-- Creates the development and test roles and databases when they
-- are missing. Existing roles and databases are preserved unchanged.
--
-- Run as a PostgreSQL superuser through setup_local_databases.ps1,
-- which provides the passwords of new roles in these environment
-- variables (never stored in this file):
--   MEDASSET_DEV_PASSWORD   password for medasset_app
--   MEDASSET_TEST_PASSWORD  password for medasset_test_app
--
-- Application tables are not created here.

\set ON_ERROR_STOP on

\getenv dev_password MEDASSET_DEV_PASSWORD
\getenv test_password MEDASSET_TEST_PASSWORD

SELECT
    EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'medasset_app')      AS dev_role_exists,
    EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'medasset_test_app') AS test_role_exists,
    EXISTS (SELECT 1 FROM pg_database WHERE datname = 'medasset_dev')   AS dev_db_exists,
    EXISTS (SELECT 1 FROM pg_database WHERE datname = 'medasset_test')  AS test_db_exists
\gset

-- Roles: login only, no superuser or administrative privileges.

\if :dev_role_exists
    \echo 'Role medasset_app already exists: preserved, password unchanged.'
\else
    CREATE ROLE medasset_app
        LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS
        PASSWORD :'dev_password';
    \echo 'Role medasset_app created.'
\endif

\if :test_role_exists
    \echo 'Role medasset_test_app already exists: preserved, password unchanged.'
\else
    CREATE ROLE medasset_test_app
        LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS
        PASSWORD :'test_password';
    \echo 'Role medasset_test_app created.'
\endif

-- Databases: each owned by its own role. Revoking the default PUBLIC
-- privileges means only the owner (and superusers) can connect,
-- so each role is limited to its own environment.

\if :dev_db_exists
    \echo 'Database medasset_dev already exists: preserved unchanged.'
\else
    CREATE DATABASE medasset_dev
        OWNER medasset_app ENCODING 'UTF8' TEMPLATE template0;
    REVOKE ALL ON DATABASE medasset_dev FROM PUBLIC;
    \echo 'Database medasset_dev created.'
\endif

\if :test_db_exists
    \echo 'Database medasset_test already exists: preserved unchanged.'
\else
    CREATE DATABASE medasset_test
        OWNER medasset_test_app ENCODING 'UTF8' TEMPLATE template0;
    REVOKE ALL ON DATABASE medasset_test FROM PUBLIC;
    \echo 'Database medasset_test created.'
\endif

-- Final state report (no passwords are shown).

SELECT rolname, rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls, rolcanlogin
FROM pg_roles
WHERE rolname IN ('medasset_app', 'medasset_test_app')
ORDER BY rolname;

SELECT d.datname, pg_get_userbyid(d.datdba) AS owner,
       pg_encoding_to_char(d.encoding) AS encoding, d.datacl
FROM pg_database d
WHERE d.datname IN ('medasset_dev', 'medasset_test')
ORDER BY d.datname;
