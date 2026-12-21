FROM php:8.3-cli-bookworm

ARG UID=1000
ARG GID=1000

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip curl ca-certificates ripgrep libzip-dev libicu-dev \
    && docker-php-ext-install pdo_mysql zip intl pcntl bcmath \
    && pecl install redis && docker-php-ext-enable redis \
    && curl -fsSL https://deb.nodesource.com/setup_22.x | bash - \
    && apt-get install -y --no-install-recommends nodejs \
    && rm -rf /var/lib/apt/lists/*

# Official agent CLIs, unmodified. Each one handles its own login.
RUN npm install -g @anthropic-ai/claude-code @openai/codex @google/gemini-cli

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Docker CLI and Compose for DevOps (config ghost.agent_docker). The host's socket is mounted at
# /run/ghost/docker.sock, off the default path, and only DevOps' edit steps get DOCKER_HOST for it.
COPY --from=docker:27-cli /usr/local/bin/docker /usr/local/bin/docker
COPY --from=docker:27-cli /usr/local/libexec/docker/cli-plugins/docker-compose /usr/local/libexec/docker/cli-plugins/docker-compose

# Git shim ahead of /usr/bin/git on PATH: agent CLIs (GHOST_AGENT=1) cannot commit, branch, reset or push.
COPY docker/worker/bin/git /usr/local/bin/git
RUN chmod 0755 /usr/local/bin/git

# ghost-jail: agent CLIs can open only their project folder (Linux Landlock, no root needed).
# ghost-bash-guard: Claude's shell commands are checked before they run (a PreToolUse hook).
RUN command -v python3 >/dev/null || (apt-get update && apt-get install -y --no-install-recommends python3 && rm -rf /var/lib/apt/lists/*)
COPY docker/worker/bin/ghost-jail docker/worker/bin/ghost-bash-guard /usr/local/bin/
RUN chmod 0755 /usr/local/bin/ghost-jail /usr/local/bin/ghost-bash-guard

# Runs the two queue workers (docker/worker/supervisord.conf).
RUN apt-get update && apt-get install -y --no-install-recommends supervisor && rm -rf /var/lib/apt/lists/*

RUN groupadd -g ${GID} ghost && useradd -u ${UID} -g ${GID} -m -s /bin/bash ghost \
    && mkdir -p /home/ghost/.claude /home/ghost/.codex /home/ghost/.gemini \
    && chown -R ghost:ghost /home/ghost
USER ghost
WORKDIR /var/www/html
