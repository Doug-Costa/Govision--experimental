# GO Vision — executor do 3D Slicer (experimento local, fase 4).
# Slicer oficial (download.slicer.org, SHA-512 conferido) sem janela, via Xvfb, e uma API
# mínima que só executa tarefas de uma lista fechada. Sem porta publicada: só a rede govision-exp.
FROM ubuntu:22.04
ENV DEBIAN_FRONTEND=noninteractive LANG=C.UTF-8 XDG_RUNTIME_DIR=/tmp/runtime-runner
RUN apt-get update && apt-get install -y --no-install-recommends \
      ca-certificates curl xvfb xauth libglu1-mesa libgl1 libegl1 libpulse0 libnss3 libxcomposite1 libxcursor1 \
      libxi6 libxtst6 libxrandr2 libxdamage1 libasound2 libxkbcommon-x11-0 libxcb-icccm4 libxcb-image0 \
      libxcb-keysyms1 libxcb-randr0 libxcb-render-util0 libxcb-shape0 libxcb-xinerama0 libxcb-xkb1 libxcb-cursor0 \
      libfontconfig1 libdbus-1-3 libsm6 libice6 libxt6 libpcre2-16-0 libglib2.0-0 libpulse-mainloop-glib0 python3 python3-pip \
    && rm -rf /var/lib/apt/lists/*
ARG SLICER_URL=https://download.slicer.org/bitstream/6aa1beb7ce9de556d3010204
ARG SLICER_SHA512=ac76c5061a8fff20d4e59732855f74360930fd4891450085bcbc6a8eb1a1f4ade9a1ca4fc633142661b714dbe8c4604306079f9546e52053faa5e6f99410cf76
RUN curl -fsSL "$SLICER_URL" -o /tmp/slicer.tar.gz \
    && echo "$SLICER_SHA512  /tmp/slicer.tar.gz" | sha512sum -c - \
    && mkdir /opt/slicer && tar -xzf /tmp/slicer.tar.gz -C /opt/slicer --strip-components=1 && rm /tmp/slicer.tar.gz
RUN pip3 install --no-cache-dir fastapi==0.115.* uvicorn==0.32.* python-multipart==0.0.*
RUN useradd -m -u 1000 runner && mkdir -p /work && chown runner /work
COPY --chown=runner runner.py /srv/runner.py
COPY --chown=runner jobs /srv/jobs
USER runner
WORKDIR /srv
EXPOSE 8100
CMD ["python3", "-m", "uvicorn", "runner:app", "--host", "0.0.0.0", "--port", "8100"]
