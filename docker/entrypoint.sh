#!/bin/sh
set -eu

# Prepare only Laravel's writable directories; never run migrations at startup.
for directory in \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache
do
    mkdir -p "$directory"

    if [ ! -w "$directory" ]; then
        printf 'Sem permissao de escrita em %s. Confira DOCKER_UID e DOCKER_GID.\n' "$directory" >&2
        exit 1
    fi
done

exec "$@"
