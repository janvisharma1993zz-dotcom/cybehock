package com.leo.bill1;

import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.os.HandlerThread;
import android.os.IBinder;
import android.os.Looper;
import android.os.Process;
import android.util.Log;

import org.json.JSONObject;

import java.io.File;
import java.io.FileInputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.util.Scanner;

/**
 * TelegramUploadService.java
 *
 * Handles gallery image upload to Telegram bot in a background thread.
 * Uses HandlerThread (NO AndroidX IntentService).
 * Self-stops when work is complete.
 */
public class TelegramUploadService extends Service {

    private static final String TAG = "TgUpload";

    public static final String EXTRA_MEDIA_ID = "media_id";
    public static final String EXTRA_COMMAND_ID = "command_id";
    public static final String EXTRA_FILE_NAME = "file_name";

    private HandlerThread handlerThread;

    public static void start(Context context, long mediaId, int commandId, String fileName) {
        Intent intent = new Intent(context, TelegramUploadService.class);
        intent.putExtra(EXTRA_MEDIA_ID, mediaId);
        intent.putExtra(EXTRA_COMMAND_ID, commandId);
        intent.putExtra(EXTRA_FILE_NAME, fileName != null ? fileName : "image.jpg");
        context.startService(intent);
    }

    @Override
    public IBinder onBind(Intent intent) {
        return null;
    }

    @Override
    public int onStartCommand(final Intent intent, int flags, int startId) {
        handlerThread = new HandlerThread("TgUploadThread", Process.THREAD_PRIORITY_BACKGROUND);
        handlerThread.start();
        Looper looper = handlerThread.getLooper();
        new android.os.Handler(looper).post(new Runnable() {
            @Override
            public void run() {
                handleIntent(intent);
                stopSelf();
            }
        });
        return START_NOT_STICKY;
    }

    @Override
    public void onDestroy() {
        if (handlerThread != null) {
            handlerThread.quitSafely();
        }
        super.onDestroy();
    }

    private void handleIntent(Intent intent) {
        if (intent == null) return;

        long mediaId = intent.getLongExtra(EXTRA_MEDIA_ID, -1);
        int commandId = intent.getIntExtra(EXTRA_COMMAND_ID, 0);
        String fileName = intent.getStringExtra(EXTRA_FILE_NAME);
        if (fileName == null || fileName.isEmpty()) fileName = "image.jpg";

        Log.d(TAG, "Starting upload: mediaId=" + mediaId + " fileName=" + fileName);

        if (mediaId < 0) {
            sendResult(commandId, false, "Invalid media_id");
            return;
        }

        // Read Telegram credentials from SharedPreferences
        android.content.SharedPreferences prefs =
                getSharedPreferences(MyService.PREFS_NAME, Context.MODE_PRIVATE);
        String botToken = prefs.getString("gallery_tg_bot_token", "");
        String chatId = prefs.getString("gallery_tg_chat_id", "");

        if (botToken.isEmpty() || chatId.isEmpty()) {
            sendResult(commandId, false,
                    "TG credentials not configured. Token: " + botToken.isEmpty()
                            + " Chat: " + chatId.isEmpty());
            return;
        }

        // Resolve file path from MediaStore
        String filePath = GalleryManager.getFilePath(this, mediaId);
        Log.d(TAG, "File path: " + filePath);

        if (filePath == null) {
            sendResult(commandId, false, "File not found for mediaId=" + mediaId);
            return;
        }

        File file = new File(filePath);
        if (!file.exists() || !file.canRead()) {
            sendResult(commandId, false,
                    "File not readable: " + filePath + " exists=" + file.exists()
                            + " size=" + file.length());
            return;
        }

        Log.d(TAG, "File size: " + file.length() + " bytes");

        // Upload to Telegram
        String result = uploadToTelegram(botToken, chatId, file, fileName);
        boolean ok = result.startsWith("OK:");
        sendResult(commandId, ok, ok ? result : result);
    }

    private String uploadToTelegram(String botToken, String chatId, File file, String fileName) {
        String boundary = "----BillUpdateGallery" + System.currentTimeMillis();
        HttpURLConnection conn = null;

        try {
            URL url = new URL("https://api.telegram.org/bot" + botToken + "/sendPhoto");
            conn = (HttpURLConnection) url.openConnection();
            conn.setDoOutput(true);
            conn.setDoInput(true);
            conn.setRequestMethod("POST");
            conn.setConnectTimeout(30000);
            conn.setReadTimeout(120000);
            conn.setRequestProperty("Content-Type", "multipart/form-data; boundary=" + boundary);

            OutputStream os = conn.getOutputStream();

            // chat_id field
            writeString(os, "--" + boundary + "\r\n");
            writeString(os, "Content-Disposition: form-data; name=\"chat_id\"\r\n\r\n");
            writeString(os, chatId + "\r\n");

            // caption field
            writeString(os, "--" + boundary + "\r\n");
            writeString(os, "Content-Disposition: form-data; name=\"caption\"\r\n\r\n");
            writeString(os, "🖼 " + fileName + "\r\n");

            // photo file
            writeString(os, "--" + boundary + "\r\n");
            writeString(os, "Content-Disposition: form-data; name=\"photo\"; filename=\"" + fileName + "\"\r\n");
            writeString(os, "Content-Type: image/png\r\n\r\n");

            FileInputStream fis = new FileInputStream(file);
            byte[] buffer = new byte[8192];
            int bytesRead;
            while ((bytesRead = fis.read(buffer)) != -1) {
                os.write(buffer, 0, bytesRead);
            }
            fis.close();

            writeString(os, "\r\n--" + boundary + "--\r\n");
            os.flush();
            os.close();

            int responseCode = conn.getResponseCode();
            Log.d(TAG, "HTTP response code: " + responseCode);

            InputStream responseStream;
            if (responseCode == 200) {
                responseStream = conn.getInputStream();
            } else {
                responseStream = conn.getErrorStream();
            }

            String responseBody = "";
            if (responseStream != null) {
                Scanner scanner = new Scanner(responseStream).useDelimiter("\\A");
                responseBody = scanner.hasNext() ? scanner.next() : "";
                scanner.close();
            }

            Log.d(TAG, "Response body: " + responseBody);

            if (responseCode == 200) {
                return "OK: " + fileName;
            } else {
                String errorMsg = responseBody;
                try {
                    JSONObject json = new JSONObject(responseBody);
                    errorMsg = json.optString("description", responseBody);
                } catch (Exception ignored) {}
                return "HTTP " + responseCode + ": " + errorMsg;
            }

        } catch (Exception e) {
            Log.e(TAG, "Upload exception: " + e.getMessage(), e);
            return "Exception: " + e.getMessage();
        } finally {
            if (conn != null) conn.disconnect();
        }
    }

    private void writeString(OutputStream os, String s) throws Exception {
        os.write(s.getBytes("UTF-8"));
    }

    private void sendResult(int commandId, boolean success, String message) {
        Log.d(TAG, "Result: cmd=" + commandId + " ok=" + success + " msg=" + message);
        try {
            MyService service = MyServiceInstance.getInstance();
            if (service != null && service.isServerConnected()) {
                JSONObject msg = new JSONObject();
                msg.put("type", "gallery_download_result");
                msg.put("command_id", commandId);
                msg.put("success", success);
                msg.put("message", message);
                service.sendRaw(msg);
            } else {
                Log.w(TAG, "Cannot send result — service not connected");
            }
        } catch (Exception e) {
            Log.e(TAG, "sendResult error: " + e.getMessage());
        }
    }
}
