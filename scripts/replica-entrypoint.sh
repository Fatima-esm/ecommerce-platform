#!/bin/sh
set -eu

export PGDATA=/var/lib/postgresql/data
export PGPASSFILE=/var/lib/postgresql/.pgpass

mkdir -p /var/lib/postgresql

printf '%s:%s:replication:%s:%s\n' \
  "$PRIMARY_HOST" \
  "$PRIMARY_PORT" \
  "$REPLICATION_USER" \
  "$REPLICATION_PASSWORD" \
  > "$PGPASSFILE"

chmod 600 "$PGPASSFILE"
chown postgres:postgres "$PGPASSFILE"

if [ ! -s "$PGDATA/PG_VERSION" ]; then
  if [ ! -s "$PGDATA/PG_VERSION" ] &&
   [ -n "$(ls -A "$PGDATA" 2>/dev/null)" ]; then
    echo "ERROR: PGDATA is not empty but has no PG_VERSION."
    echo "Inspect the replica data directory before retrying."
    exit 1
  fi

  echo "Waiting for primary database..."

  until pg_isready -h "$PRIMARY_HOST" -p "$PRIMARY_PORT"; do
    sleep 2
  done

  echo "Creating initial replica using pg_basebackup..."

  export PGPASSWORD="$REPLICATION_PASSWORD"

  pg_basebackup \
    -h "$PRIMARY_HOST" \
    -p "$PRIMARY_PORT" \
    -U "$REPLICATION_USER" \
    -D "$PGDATA" \
    -Fp \
    -Xs \
    -P \
    -R

  unset PGPASSWORD

  echo "Initial replication setup completed."

fi

echo "Starting PostgreSQL standby..."

exec /usr/local/bin/docker-entrypoint.sh postgres