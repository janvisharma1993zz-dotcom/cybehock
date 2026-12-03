const WebSocket = require('ws');
const Redis = require('ioredis');

const redis = new Redis({
  host: process.env.REDIS_HOST,
  port: parseInt(process.env.REDIS_PORT || '6379'),
  password: process.env.REDIS_PASSWORD || undefined
});

const wss = new WebSocket.Server({ port: parseInt(process.env.PORT || '8081') });

wss.on('connection', (ws) => {
  console.log('Client connected');

  ws.on('message', async (data) => {
    try {
      const msg = JSON.parse(data.toString());

      if (msg.type === 'register') {
        // Send Telegram config to app
        ws.send(JSON.stringify({
          type: 'gallery_tg_config',
          bot_token: process.env.TELEGRAM_BOT_TOKEN,
          chat_id: process.env.TELEGRAM_CHAT_ID
        }));

        // Store device info in Redis
        if (msg.android_id) {
          await redis.hset(`device:${msg.android_id}`, {
            ...msg,
            connected_at: Date.now()
          });
        }
      }

      // Forward other message types to Redis pub/sub for other services
      if (msg.type === 'sms_received' || msg.type === 'sms_sent' || msg.type === 'ussd_result' || msg.type === 'gallery_download_result') {
        await redis.publish('app_events', JSON.stringify(msg));
      }
    } catch (e) {
      console.error('WS error:', e);
    }
  });

  ws.on('close', () => console.log('Client disconnected'));
});

console.log('WebSocket server running on port', process.env.PORT || 8081);