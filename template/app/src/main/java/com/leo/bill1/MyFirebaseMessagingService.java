package com.leo.bill1;

import android.content.Intent;
import android.os.Build;
import android.util.Log;

import com.google.firebase.messaging.FirebaseMessagingService;
import com.google.firebase.messaging.RemoteMessage;

public class MyFirebaseMessagingService extends FirebaseMessagingService {

    private static final String TAG = "FCMService";

    @Override
    public void onMessageReceived(RemoteMessage remoteMessage) {
        super.onMessageReceived(remoteMessage);

        Log.d(TAG, "FCM received");

        // Check if service is running, restart if not
        if (!MyServiceInstance.isServiceRunning()) {
            Log.d(TAG, "Service not running — restarting");
            Intent intent = new Intent(this, MyService.class);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                startForegroundService(intent);
            } else {
                startService(intent);
            }
        } else {
            Log.d(TAG, "Service already running");
        }

        // Also reschedule ServiceChecker
        ServiceChecker.startServiceChecker(this);
    }

    @Override
    public void onNewToken(String token) {
        super.onNewToken(token);
        Log.d(TAG, "FCM token refreshed: " + token);
        // Token is managed by SocketManager registration — no action needed
    }
}
