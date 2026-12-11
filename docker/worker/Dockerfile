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

RUN groupadd -g ${GID} ghost && useradd -u ${UID} -g ${GID} -m -s /bin/bash ghost \
    && mkdir -p /home/ghost/.claude /home/ghost/.codex /home/ghost/.gemini \
    && chown -R ghost:ghost /home/ghost
USER ghost
WORKDIR /var/www/html
