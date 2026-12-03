# Test mail server of the virtual test setup (FSD §8c tests): SMTP with
# STARTTLS and login on 587, control API on 8025. Not deployed anywhere.
FROM python:3.12-slim
RUN apt-get update \
    && apt-get install -y --no-install-recommends openssl \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*
COPY mail_sink.py entrypoint.sh /opt/mail-sink/
RUN chmod 755 /opt/mail-sink/entrypoint.sh
EXPOSE 587 8025
ENTRYPOINT ["/opt/mail-sink/entrypoint.sh"]
