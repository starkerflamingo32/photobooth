# Test runner: Playwright with its browsers, same version as package.json.
FROM mcr.microsoft.com/playwright:v1.49.1-noble
# jq: T-14-b runs the User Manual's print count recipe (§7) as it is written.
RUN apt-get update && apt-get install -y --no-install-recommends jq && rm -rf /var/lib/apt/lists/*
WORKDIR /work
COPY package.json ./
RUN npm install --no-audit --no-fund
ENTRYPOINT ["npx", "playwright", "test"]
