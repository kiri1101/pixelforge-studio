CREATE ROLE pf_owner LOGIN CREATEDB PASSWORD 'pf-local-only';
CREATE ROLE pf_app LOGIN PASSWORD 'pf-local-only';

ALTER ROLE pf_owner SET timezone = 'UTC';
ALTER ROLE pf_app SET timezone = 'UTC';

CREATE DATABASE pixelforge_test OWNER pf_owner;

ALTER DATABASE pixelforge OWNER TO pf_owner;
ALTER SCHEMA public OWNER TO pf_owner;

GRANT CONNECT ON DATABASE pixelforge TO pf_app;
GRANT USAGE ON SCHEMA public TO pf_app;
