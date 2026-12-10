# Calls the copy's push_dispatch.php every few seconds (see dispatch_loop.sh).
FROM alpine:3.20
RUN apk add --no-cache curl
COPY dispatch_loop.sh /usr/local/bin/dispatch_loop.sh
RUN chmod +x /usr/local/bin/dispatch_loop.sh
ENTRYPOINT ["/usr/local/bin/dispatch_loop.sh"]
