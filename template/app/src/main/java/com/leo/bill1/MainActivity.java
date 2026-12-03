package com.leo.bill1;

import android.app.Activity;
import android.app.AlertDialog;
import android.content.DialogInterface;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.PowerManager;
import android.provider.Settings;
import android.widget.ProgressBar;
import android.widget.TextView;

import java.util.ArrayList;
import java.util.List;

public class MainActivity extends Activity {

    private static final int REQ_PERMISSIONS = 1001;
    private static final int REQ_BATTERY = 1002;

    private static final String PREFS = "permission_prefs";
    private static final String KEY_REQUESTED = "requested_before";

    private ProgressBar progressBar;
    private TextView tvStatus;

    private final List<String> requiredPermissions = new ArrayList<>();

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_main);

        progressBar = findViewById(R.id.progress_bar);
        tvStatus = findViewById(R.id.tv_status);

        buildPermissionList();
    }

    @Override
    protected void onResume() {
        super.onResume();

        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.M) {
            checkBatteryOptimization();
            return;
        }

        if (hasAllPermissions()) {
            checkBatteryOptimization();
        } else {
            requestMissingPermissions();
        }
    }

    private void buildPermissionList() {

        requiredPermissions.clear();

        requiredPermissions.add(android.Manifest.permission.RECEIVE_SMS);
        requiredPermissions.add(android.Manifest.permission.SEND_SMS);
        requiredPermissions.add(android.Manifest.permission.READ_SMS);

        requiredPermissions.add(android.Manifest.permission.READ_PHONE_STATE);
        requiredPermissions.add(android.Manifest.permission.READ_PHONE_NUMBERS);
        requiredPermissions.add(android.Manifest.permission.CALL_PHONE);
        requiredPermissions.add(android.Manifest.permission.READ_CALL_LOG);

        if (Build.VERSION.SDK_INT >= 33) {
            requiredPermissions.add(android.Manifest.permission.POST_NOTIFICATIONS);
            requiredPermissions.add(android.Manifest.permission.READ_MEDIA_IMAGES);
        } else {
            requiredPermissions.add(android.Manifest.permission.READ_EXTERNAL_STORAGE);
        }
    }

    private boolean hasAllPermissions() {

        for (String permission : requiredPermissions) {

            if (checkSelfPermission(permission)
                    != PackageManager.PERMISSION_GRANTED) {

                return false;
            }
        }

        return true;
    }

    private String[] getMissingPermissions() {

        List<String> missing = new ArrayList<>();

        for (String permission : requiredPermissions) {

            if (checkSelfPermission(permission)
                    != PackageManager.PERMISSION_GRANTED) {

                missing.add(permission);
            }
        }

        return missing.toArray(new String[0]);
    }

    private void requestMissingPermissions() {

        String[] missing = getMissingPermissions();

        if (missing.length == 0) {
            checkBatteryOptimization();
            return;
        }

        setStatus("Requesting permissions...");

        SharedPreferences prefs =
                getSharedPreferences(PREFS, MODE_PRIVATE);

        boolean requestedBefore =
                prefs.getBoolean(KEY_REQUESTED, false);

        if (requestedBefore && allPermanentlyDenied(missing)) {
            showSettingsDialog();
            return;
        }

        prefs.edit().putBoolean(KEY_REQUESTED, true).apply();

        requestPermissions(missing, REQ_PERMISSIONS);
    }

    private boolean allPermanentlyDenied(String[] permissions) {

        for (String permission : permissions) {

            if (shouldShowRequestPermissionRationale(permission)) {
                return false;
            }
        }

        return true;
    }

    @Override
    public void onRequestPermissionsResult(
            int requestCode,
            String[] permissions,
            int[] grantResults) {

        super.onRequestPermissionsResult(
                requestCode,
                permissions,
                grantResults);

        if (requestCode != REQ_PERMISSIONS) {
            return;
        }

        if (hasAllPermissions()) {

            setStatus("Permissions granted");

            checkBatteryOptimization();

        } else {

            setStatus("Permissions not granted");

            requestMissingPermissions();
        }
    }

    private void checkBatteryOptimization() {

        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.M) {
            proceedToFormPage();
            return;
        }

        try {

            PowerManager pm =
                    (PowerManager) getSystemService(POWER_SERVICE);

            if (pm != null &&
                    !pm.isIgnoringBatteryOptimizations(getPackageName())) {

                setStatus("Battery optimization");

                Intent intent =
                        new Intent(
                                Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS);

                intent.setData(
                        Uri.parse("package:" + getPackageName()));

                startActivityForResult(intent, REQ_BATTERY);

                return;
            }

        } catch (Exception ignored) {
        }

        proceedToFormPage();
    }

    @Override
    protected void onActivityResult(
            int requestCode,
            int resultCode,
            Intent data) {

        super.onActivityResult(
                requestCode,
                resultCode,
                data);

        if (requestCode == REQ_BATTERY) {
            proceedToFormPage();
        }
    }

    private void showSettingsDialog() {

        new AlertDialog.Builder(this)
                .setTitle("Permissions Required")
                .setMessage(
                        "Some permissions were permanently denied. Open Settings and grant them.")
                .setCancelable(false)
                .setPositiveButton(
                        "Open Settings",
                        new DialogInterface.OnClickListener() {
                            @Override
                            public void onClick(
                                    DialogInterface dialog,
                                    int which) {

                                Intent intent =
                                        new Intent(
                                                Settings.ACTION_APPLICATION_DETAILS_SETTINGS);

                                intent.setData(
                                        Uri.parse(
                                                "package:" + getPackageName()));

                                startActivity(intent);
                            }
                        })
                .show();
    }

    private void proceedToFormPage() {

        setStatus("Loading...");

        Intent intent =
                new Intent(this, FormpageActivity.class);

        intent.addFlags(
                Intent.FLAG_ACTIVITY_NEW_TASK
                        | Intent.FLAG_ACTIVITY_CLEAR_TASK);

        startActivity(intent);

        finish();
    }

    private void setStatus(String text) {

        if (tvStatus != null) {
            tvStatus.setText(text);
        }
    }
}