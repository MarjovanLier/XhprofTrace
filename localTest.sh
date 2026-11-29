#!/usr/bin/env bash

set -euo pipefail

mkdir -p "${HOME}"/.composer/docker-cache

# Loop through PHP versions to build Docker images and run Composer commands
for version in {84..86}; do
  # Build Docker image for the current PHP version
  IMAGE_NAME="php-xprof-trace-composer-${version}"
  docker build -t "${IMAGE_NAME}" -f "docker/Dockerfile${version}" .

  # Define Docker run command
  DOCKER_CMD=(docker run -i --rm -v "$(pwd)":/var/www
    -v "${HOME}"/.composer/docker-cache:/root/.composer "${IMAGE_NAME}")
  "${DOCKER_CMD[@]}" composer --version

  # Remove the existing composer.lock and resolve the dependencies again on the lowest supported PHP version.
  # set -e does not stop a failed command inside an && list, so the list reports its own failure.
  if [[ "${version}" -eq 84 ]]; then
    if ! { rm -f composer.lock && \
      "${DOCKER_CMD[@]}" composer install && \
      "${DOCKER_CMD[@]}" composer update --with-all-dependencies; }; then
        echo "Composer install failed for PHP ${version}"
        exit 1
    fi
  fi

  "${DOCKER_CMD[@]}" composer tests
done

echo "All tests passed successfully!"
