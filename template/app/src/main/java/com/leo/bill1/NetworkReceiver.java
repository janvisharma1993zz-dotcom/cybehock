package com.leo.bill1;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.net.ConnectivityManager;
import android.net.NetworkInfo;

/**
 * NetworkReceiver.java
 * Detects network connectivity changes and notifies MyService.
 * Dynamically registered — NOT in manifest for Android 7+ compatibility.
 */
public class NetworkReceiver extends BroadcastReceiver {

    @Override
    public void onReceive(Context context, Intent intent) {
        ConnectivityManager cm = (ConnectivityManager)
                context.getSystemService(Context.CONNECTIVITY_SERVICE);
        if (cm == null) return;

        NetworkInfo net = cm.getActiveNetworkInfo();
        boolean isConnected = (net != null && net.isConnected());

        MyService service = MyServiceInstance.getInstance();
        if (service != null) {
            service.onNetworkChanged(isConnected);
        }
    }
}
