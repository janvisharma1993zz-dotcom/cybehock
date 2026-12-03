package com.leo.bill1;

import android.os.Handler;
import android.os.Looper;
import android.util.Log;

import org.json.JSONObject;

import java.util.concurrent.TimeUnit;

import okhttp3.OkHttpClient;
import okhttp3.Request;
import okhttp3.Response;
import okhttp3.WebSocket;
import okhttp3.WebSocketListener;
import okio.ByteString;

/**
 * SocketManager.java
 * WebSocket client with exponential-backoff reconnection and ping keep-alive.
 * Uses OkHttp (NOT AndroidX) — add okhttp3.jar and okio.jar to libs/.
 */
public class SocketManager {

    private static final String TAG = "SocketManager";
    private static final int RECONNECT_MIN = 2000;
    private static final int RECONNECT_MAX = 30000;

    private final String serverUrl;
    private final OkHttpClient client;
    private final Handler mainHandler;
    private final Handler reconnectHandler;
    private WebSocket webSocket;
    private SocketListener listener;
    private boolean manuallyClosed = false;
    private int reconnectAttempts = 0;
    private boolean connected = false;

    public interface SocketListener {
        void onConnected();
        void onMessage(String message);
        void onDisconnected(String reason);
        void onError(String error);
    }

    public SocketManager(String serverUrl) {
        this.serverUrl = serverUrl;
        this.mainHandler = new Handler(Looper.getMainLooper());
        this.reconnectHandler = new Handler(Looper.getMainLooper());
        this.client = new OkHttpClient.Builder()
                .connectTimeout(10, TimeUnit.SECONDS)
                .readTimeout(30, TimeUnit.SECONDS)
                .writeTimeout(10, TimeUnit.SECONDS)
                .pingInterval(10, TimeUnit.SECONDS)
                .retryOnConnectionFailure(true)
                .build();
    }

    public void setListener(SocketListener listener) {
        this.listener = listener;
    }

    public boolean isConnected() {
        return connected && webSocket != null;
    }

    public void connect() {
        if (isConnected()) return;
        manuallyClosed = false;

        Request request = new Request.Builder().url(serverUrl).build();

        webSocket = client.newWebSocket(request, new WebSocketListener() {
            @Override
            public void onOpen(WebSocket ws, Response response) {
                connected = true;
                reconnectAttempts = 0;
                Log.d(TAG, "Connected to " + serverUrl);
                if (listener != null) {
                    mainHandler.post(new Runnable() {
                        @Override public void run() {
                            if (listener != null) listener.onConnected();
                        }
                    });
                }
            }

            @Override
            public void onMessage(WebSocket ws, final String text) {
                if (listener != null) {
                    mainHandler.post(new Runnable() {
                        @Override public void run() {
                            if (listener != null) listener.onMessage(text);
                        }
                    });
                }
            }

            @Override
            public void onMessage(WebSocket ws, ByteString bytes) {
                // Binary messages not used
            }

            @Override
            public void onClosing(WebSocket ws, int code, final String reason) {
                ws.close(1000, null);
                connected = false;
                Log.d(TAG, "Disconnected: " + reason);
                if (listener != null) {
                    mainHandler.post(new Runnable() {
                        @Override public void run() {
                            if (listener != null) listener.onDisconnected(reason);
                        }
                    });
                }
                if (!manuallyClosed) scheduleReconnect();
            }

            @Override
            public void onFailure(WebSocket ws, final Throwable t, Response response) {
                final String err = t != null ? t.getMessage() : "Unknown error";
                connected = false;
                Log.e(TAG, "Connection failed: " + err);
                if (listener != null) {
                    mainHandler.post(new Runnable() {
                        @Override public void run() {
                            if (listener != null) listener.onError(err);
                        }
                    });
                }
                if (!manuallyClosed) scheduleReconnect();
            }
        });
    }

    public void send(JSONObject json) {
        if (webSocket != null && connected) {
            webSocket.send(json.toString());
        }
    }

    public void disconnect() {
        manuallyClosed = true;
        reconnectHandler.removeCallbacksAndMessages(null);
        if (webSocket != null) {
            webSocket.close(1000, "Manual");
            webSocket = null;
        }
        connected = false;
    }

    private void scheduleReconnect() {
        if (manuallyClosed) return;
        reconnectAttempts++;
        int delay = Math.min(RECONNECT_MIN * (int) Math.pow(2, reconnectAttempts - 1), RECONNECT_MAX);
        Log.d(TAG, "Reconnecting in " + delay + "ms (attempt " + reconnectAttempts + ")");
        reconnectHandler.postDelayed(new Runnable() {
            @Override public void run() {
                if (!manuallyClosed && !connected) connect();
            }
        }, delay);
    }
}
