# Optional: run GreenLoop on any Docker-capable host (e.g. Render). Check that the php:8.5-cli tag exists for your host.
FROM php:8.5-cli
WORKDIR /app
COPY . /app
ENV GREENLOOP_DB=/tmp/greenloop.sqlite
EXPOSE 8080
# The SQLite file lives in /tmp, so it is recreated (with the sample slots) on each start.
CMD ["sh", "-c", "php database/seed.php && php -S 0.0.0.0:${PORT:-8080} -t public"]
