FROM php:8.3-apache

# PostgreSQL 用 PDO ドライバのインストール
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

# 本番向け php.ini をベースにし、タイムゾーンやセッション設定を追加
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '%s\n' \
        'date.timezone = Asia/Tokyo' \
        'expose_php = Off' \
        'session.use_strict_mode = 1' \
        'session.cookie_httponly = 1' \
        'session.gc_maxlifetime = 7200' \
        > "$PHP_INI_DIR/conf.d/app.ini"

# Apache MPM の競合防止・セキュリティヘッダ・動的 PORT 対応（Render 対応）
ENV PORT=8080

RUN a2dismod mpm_event mpm_worker || true \
    && a2enmod mpm_prefork rewrite \
    && printf 'Listen ${PORT}\n' > /etc/apache2/ports.conf \
    && printf '%s\n' \
        '<VirtualHost *:${PORT}>' \
        '    DocumentRoot /var/www/html/public' \
        '    <Directory /var/www/html/public>' \
        '        Options -Indexes +FollowSymLinks' \
        '        AllowOverride All' \
        '        Require all granted' \
        '    </Directory>' \
        '    ErrorLog ${APACHE_LOG_DIR}/error.log' \
        '    CustomLog ${APACHE_LOG_DIR}/access.log combined' \
        '</VirtualHost>' \
        > /etc/apache2/sites-available/000-default.conf \
    && printf '%s\n' \
        'ServerName localhost' \
        'ServerTokens Prod' \
        'ServerSignature Off' \
        > /etc/apache2/conf-available/security-custom.conf \
    && a2enconf security-custom

WORKDIR /var/www/html

COPY public/ /var/www/html/public/
COPY src/ /var/www/html/src/
COPY views/ /var/www/html/views/
COPY sql/ /var/www/html/sql/

RUN chmod -R a+rX /var/www/html

EXPOSE 8080
