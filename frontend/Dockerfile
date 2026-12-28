FROM node:24-alpine AS build
WORKDIR /app
COPY package.json package-lock.json ./
# Give live services CPU priority when building on the shared VPS.
RUN nice -n 15 npm ci --no-audit --no-fund
COPY . .
RUN nice -n 15 npm run build
FROM node:24-alpine
WORKDIR /app
ENV HOST=0.0.0.0 PORT=3000 NODE_ENV=production
COPY --from=build --chown=node:node /app/.output ./.output
USER node
CMD ["node", ".output/server/index.mjs"]
