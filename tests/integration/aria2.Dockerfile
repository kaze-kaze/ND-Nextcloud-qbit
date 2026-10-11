FROM alpine:3.22

RUN apk add --no-cache aria2 && mkdir -p /config /downloads && touch /config/session.dat && chown -R 1000:1000 /config /downloads

USER 1000:1000
WORKDIR /downloads

ENTRYPOINT ["/bin/sh", "-c", "umask 002; exec aria2c \"$@\"", "aria2c"]
