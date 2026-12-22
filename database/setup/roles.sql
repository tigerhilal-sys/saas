-- يُنفَّذ مرة واحدة بحساب postgres:
--   psql -v owner_pw="'...'" -v app_pw="'...'" -v platform_pw="'...'" -v db=hader_call -f database/setup/roles.sql
-- ثلاثة أدوار منفصلة؛ لا يملك أي منها SUPERUSER ولا BYPASSRLS.
SELECT format('CREATE ROLE %I LOGIN', r) FROM unnest(ARRAY['hc_owner','hc_app','hc_platform']) r
 WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) \gexec
ALTER ROLE hc_owner    PASSWORD :owner_pw    NOSUPERUSER NOBYPASSRLS;
ALTER ROLE hc_app      PASSWORD :app_pw      NOSUPERUSER NOBYPASSRLS;
ALTER ROLE hc_platform PASSWORD :platform_pw NOSUPERUSER NOBYPASSRLS;
SELECT format('CREATE DATABASE %I OWNER hc_owner ENCODING ''UTF8'' TEMPLATE template0', :'db')
 WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'db') \gexec
\connect :db
REVOKE ALL ON SCHEMA public FROM PUBLIC;
ALTER SCHEMA public OWNER TO hc_owner;
GRANT USAGE ON SCHEMA public TO hc_app, hc_platform;
