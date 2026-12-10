# One-time database copy for the CitiSense frelean copy.
# Runs copy_database.sh once and stops; it does not run a database server.
FROM mysql:8.4
COPY copy_database.sh /usr/local/bin/copy_database.sh
RUN chmod +x /usr/local/bin/copy_database.sh
ENTRYPOINT ["/usr/local/bin/copy_database.sh"]
