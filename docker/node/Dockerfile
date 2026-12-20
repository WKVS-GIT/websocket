FROM node:26-alpine

WORKDIR /var/www/wkvs/websocket

# Install pm2 globally
RUN npm install -g pm2

# Copy package files and install dependencies
COPY websocket/package*.json ./
RUN npm ci

# Copy the rest of the application source code
COPY websocket/ ./

# Change ownership of the websocket folder to the node user
RUN chown -R node:node /var/www/wkvs/websocket

# Expose port
EXPOSE 3000

# Entrypoint script: Copy gridstack as root into the shared volume, then drop privileges and start pm2 as node
ENTRYPOINT ["sh", "-c", "pm2-runtime start index.js"]
