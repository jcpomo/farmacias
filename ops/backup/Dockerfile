# Imagen de copias de Gesfar (spec del hito 7, §5.1): volcado diario y binlogs cifrados con age hacia S3.
# mariadb-binlog solo lo trae el paquete `mariadb` (el servidor completo; mariadb-client no lo incluye, comprobado en
# Alpine 3.22), por eso se instala; no se arranca ningún servidor.
# Las versiones de los paquetes las fija la rama de Alpine; mariadb-client y mariadb (por mariadb-binlog) son la 11.4,
# la misma serie que el servidor.
FROM alpine:3.22

RUN apk add --no-cache bash coreutils curl jq tzdata util-linux-misc zstd age aws-cli mariadb-client mariadb supercronic \
 && mkdir -p /var/lib/gesfar-backup \
 && chown 999:999 /var/lib/gesfar-backup

COPY --chmod=0755 bin/ /opt/gesfar-backup/bin/
COPY crontab /opt/gesfar-backup/crontab

ENV TZ=Europe/Madrid \
    PATH=/opt/gesfar-backup/bin:$PATH \
    STATE_DIR=/var/lib/gesfar-backup \
    TMPDIR=/var/lib/gesfar-backup \
    ALERT_ON_FAILURE=true \
    HOME=/tmp

# 999 es el usuario mysql de la imagen oficial de MariaDB: así puede leer los binlogs (0660) del volumen de datos.
USER 999:999
WORKDIR /var/lib/gesfar-backup
VOLUME /var/lib/gesfar-backup

CMD ["/usr/bin/supercronic", "-passthrough-logs", "/opt/gesfar-backup/crontab"]
