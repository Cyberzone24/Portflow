# Portflow-Sensor: nmap + Nuclei + net-snmp + Python, nur ausgehende Verbindungen zum Master.
# Läuft als root im Container, damit nmap SYN- und ARP-Scans nutzen kann (CAP_NET_RAW);
# ohne root fällt der Sensor auf TCP-Connect-Scans zurück.

# --- Nuclei (statisches Go-Binary aus dem GitHub-Release, Prüfsumme verifiziert) ---------------
FROM python:3.12-slim AS nuclei
ARG TARGETARCH
ARG NUCLEI_VERSION=3.11.0
COPY docker/install_nuclei.py /tmp/install_nuclei.py
RUN python /tmp/install_nuclei.py "${NUCLEI_VERSION}" "${TARGETARCH:-amd64}" /out

# --- Sensor ------------------------------------------------------------------------------------
FROM python:3.12-slim

ARG SENSOR_VERSION=dev
LABEL org.opencontainers.image.title="portflow-sensor" \
      org.opencontainers.image.source="https://github.com/cyberzone24/portflow" \
      org.opencontainers.image.version="${SENSOR_VERSION}"

RUN apt-get update \
 && apt-get install -y --no-install-recommends nmap snmp ca-certificates \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /opt/portflow-sensor
COPY pyproject.toml README.md ./
COPY portflow_sensor ./portflow_sensor
RUN pip install --no-cache-dir . && portflow-sensor info >/dev/null
# Templates lädt Nuclei beim ersten Lauf in das Zustandsverzeichnis (HOME des Nuclei-Prozesses)
COPY --from=nuclei /out/nuclei /usr/local/bin/nuclei

ENV PORTFLOW_STATE_DIR=/var/lib/portflow-sensor \
    PYTHONUNBUFFERED=1
VOLUME ["/var/lib/portflow-sensor"]

ENTRYPOINT ["portflow-sensor"]
CMD ["run"]
