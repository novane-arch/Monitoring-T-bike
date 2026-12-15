// ESP32 + INA219 + DS18B20 -> Pantau Sepeda Listrik
// Library (Library Manager): Adafruit INA219, OneWire, DallasTemperature
// Board: ESP32 Dev Module | Serial Monitor: 115200 baud
//
// Besaran yang dihitung (sesuai kartu di dasbor):
//   Tegangan          (V)    : tegangan pack di sisi baterai
//   Arus              (A)    : arus pack (nilai absolut)
//   Temperatur        (°C)   : DS18B20
//   Daya              (W)    : tegangan x arus
//   Kapasitas terpakai(Ah)   : Ah keluar sejak laporan terakhir (coulomb counting)
//   Siklus            (kali) : total Ah keluar / kapasitas nominal (disimpan permanen)
#include <WiFi.h>
#include <HTTPClient.h>
#include <Wire.h>
#include <Preferences.h>
#include <Adafruit_INA219.h>
#include <OneWire.h>
#include <DallasTemperature.h>

// =====================================================================
//  KONFIGURASI
// =====================================================================

// ---- Pilih mode Wi-Fi ------------------------------------------------
//  1 = ESP32 membuat Wi-Fi sendiri (Access Point). Laptop menyambung ke
//      Wi-Fi ESP32 ini. Laptop TIDAK punya internet selama tersambung.
//  0 = ESP32 menyambung ke Wi-Fi yang sudah ada (mis. hotspot laptop
//      Windows "Mobile hotspot", atau router).
#define USE_SOFTAP 1

const char* WIFI_SSID = "MONITORING";
const char* WIFI_PASS = "12345678";          // minimal 8 karakter

// ---- Alamat server (laptop) -----------------------------------------
//  Mode AP (USE_SOFTAP 1)      : laptop biasanya mendapat 192.168.4.2
//  Hotspot laptop Windows (0)  : laptop = 192.168.137.1
//  Router / jaringan lain (0)  : IP laptop dari `ipconfig`
//  VPS                         : "https://domainanda.com/api/telemetry"
#if USE_SOFTAP
const char* SERVER_URL = "http://192.168.4.2:8000/api/telemetry";
#else
const char* SERVER_URL = "http://192.168.137.1:8000/api/telemetry";
#endif

const char* API_KEY = "23126264dc9aabffde7979e3218fa31140ddb776ad3b7c1e";  // samakan dengan config/app.php
const int   UNIT_ID = 5;          // ANGKA id unit di dasbor (Test-1 = 5), bukan nama

// ---- Sensor & perhitungan --------------------------------------------
const int   ONEWIRE_PIN    = 4;   // DS18B20 data + resistor 4.7k ke 3.3V
const int   SERIES_CELLS   = 5;   // jumlah sel seri pack (untuk estimasi SoC)
const int   DISCHARGE_SIGN = 1;   // ganti -1 jika arus discharge terbaca negatif
const float ACTIVE_AMPS    = 0.5; // di atas arus ini dianggap sedang dipakai
// Interval kirim ke dasbor (ms). 1000 = data tampil LIVE tiap ~1 detik.
// Dasbor hanya menyimpan 1 titik riwayat per 5 detik (config/app.php ->
// history_seconds), jadi interval pendek ini tidak membengkakkan database.
const unsigned long SEND_MS = 1000;

// ---- Tambahan untuk daya / kapasitas / siklus ------------------------
const float SHUNT_OHMS     = 0.1;   // modul INA219 standar = 0.1 ohm (maks ~3.2 A).
                                    // Untuk arus sampai 20 A pakai shunt eksternal,
                                    // mis. 0.01 ohm -> isi 0.01 (maks ~32 A).
const float NOMINAL_AH     = 10.0;  // kapasitas nominal pack (sama dengan dasbor: 10 Ah)
const float CURRENT_OFFSET = 0.0;   // koreksi arus (A) bila saat tanpa beban tidak tepat 0
const bool  SEND_EXTRA     = false; // true = kirim juga field "power" dan "cycles".
                                    // Biarkan false bila server tidak memakainya
                                    // (daya & siklus dihitung dasbor dari data di atas).

// ---- Pembulatan output -----------------------------------------------
//  true  = tegangan, arus, daya, suhu, dan SoC dicetak & dikirim sebagai
//          BILANGAN BULAT (mis. 0.92 V -> 1, 37.4 C -> 37).
//  false = kembali ke desimal seperti semula.
//  Hanya tampilan/kiriman yang dibulatkan; hitungan internal (coulomb
//  counting, SoC, siklus) tetap memakai desimal penuh. Kapasitas (Ah)
//  tetap desimal karena nilainya kecil (kalau dibulatkan selalu 0).
const bool  ROUND_OUTPUT   = true;

// =====================================================================

Adafruit_INA219 ina;
OneWire oneWire(ONEWIRE_PIN);
DallasTemperature ds(&oneWire);
Preferences prefs;

bool inaOk = false;
float dischargedAh = 0;          // Ah keluar sejak laporan sukses terakhir
float totalAh = 0;               // total Ah keluar sepanjang umur pack (permanen)
float activeSec = 0, soc = 50, lastAmps = 0, lastVolt = 0, lastPower = 0;
float lastTemp = NAN;
bool socInit = false;
unsigned long lastSample = 0, lastSend = 0;

// Jumlah desimal yang dipakai: 0 bila ROUND_OUTPUT aktif, selain itu nilai normal.
int dec(int normal) {
  return ROUND_OUTPUT ? 0 : normal;
}

// Estimasi SoC dari tegangan per sel (Li-ion NMC), interpolasi linear
float socFromCell(float v) {
  static const float V[] = {3.00, 3.30, 3.50, 3.60, 3.70, 3.80, 3.90, 4.00, 4.10, 4.20};
  static const float S[] = {0, 5, 15, 25, 40, 55, 70, 80, 92, 100};
  if (v <= V[0]) return 0;
  if (v >= V[9]) return 100;
  for (int i = 1; i < 10; i++)
    if (v <= V[i]) return S[i - 1] + (S[i] - S[i - 1]) * (v - V[i - 1]) / (V[i] - V[i - 1]);
  return 100;
}

// Siklus ekuivalen = total Ah keluar / kapasitas nominal
int cycleCount() {
  return (int)(totalAh / NOMINAL_AH);
}

// ---------------------------------------------------------------------
//  Wi-Fi
// ---------------------------------------------------------------------
#if USE_SOFTAP

void startWiFi() {
  WiFi.mode(WIFI_AP);
  bool ok = WiFi.softAP(WIFI_SSID, WIFI_PASS);
  Serial.println(ok ? "[WiFi] Access Point AKTIF" : "[WiFi] GAGAL membuat Access Point");
  Serial.print("[WiFi] SSID: ");       Serial.println(WIFI_SSID);
  Serial.print("[WiFi] IP ESP32: ");   Serial.println(WiFi.softAPIP());   // 192.168.4.1
  Serial.println("[WiFi] Sambungkan laptop ke Wi-Fi ini, lalu cek IP laptop dengan ipconfig.");
}

bool wifiReady() {
  int n = WiFi.softAPgetStationNum();
  if (n == 0) {
    Serial.println("[WiFi] Belum ada perangkat yang tersambung ke AP");
    return false;
  }
  return true;
}

#else

void startWiFi() {
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASS);
  Serial.print("[WiFi] Menyambung ke ");
  Serial.println(WIFI_SSID);
}

bool wifiReady() {
  if (WiFi.status() == WL_CONNECTED) return true;
  Serial.println("[WiFi] Belum tersambung, mencoba lagi...");
  WiFi.disconnect();
  WiFi.begin(WIFI_SSID, WIFI_PASS);
  unsigned long t = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - t < 10000) delay(250);
  if (WiFi.status() == WL_CONNECTED) {
    Serial.print("[WiFi] Tersambung. IP ESP32: ");
    Serial.println(WiFi.localIP());
    return true;
  }
  Serial.println("[WiFi] GAGAL (cek SSID/password, band 2.4 GHz, hotspot menyala)");
  return false;
}

#endif

// ---------------------------------------------------------------------
//  Kirim telemetri
// ---------------------------------------------------------------------
void printReadings() {
  Serial.printf("[DATA] V=%.*f V | I=%.*f A | T=%s | P=%.*f W | Ah=%.4f | Total=%.3f Ah | Siklus=%d\n",
                dec(2), lastVolt,
                dec(2), fabs(lastAmps),
                isnan(lastTemp) ? "--" : String(lastTemp, dec(1)).c_str(),
                dec(1), lastPower,
                dischargedAh, totalAh, cycleCount());
}

void sendData() {
  // Baca suhu walau Wi-Fi belum siap, supaya tampil di Serial Monitor
  ds.requestTemperatures();
  float t = ds.getTempCByIndex(0);
  lastTemp = (t != DEVICE_DISCONNECTED_C) ? t : NAN;
  printReadings();

  if (!wifiReady()) return;

  int mins = (int)(activeSec / 60);

  String body = "{\"id\":" + String(UNIT_ID) +
                ",\"voltage\":" + String(lastVolt, dec(2)) +
                ",\"current\":" + String(fabs(lastAmps), dec(2)) +
                ",\"soc\":" + String(soc, dec(1)) +
                ",\"discharged_ah\":" + String(dischargedAh, 4) +
                ",\"usage_add_minutes\":" + String(mins);
  if (!isnan(lastTemp)) body += ",\"temp\":" + String(lastTemp, dec(1));
  if (SEND_EXTRA) {
    body += ",\"power\":" + String(lastPower, dec(1));
    body += ",\"cycles\":" + String(cycleCount());
  }
  body += "}";

  HTTPClient http;
  http.setTimeout(2000);          // pendek: bila server mati, loop sensor tidak tertahan lama
  http.begin(SERVER_URL);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-API-Key", API_KEY);
  int code = http.POST(body);
  Serial.printf("[POST] %d  %s\n", code, body.c_str());
  if (code == 200) {              // reset hanya jika server menerima
    dischargedAh = 0;
    activeSec -= mins * 60;
    prefs.putFloat("totalAh", totalAh);   // simpan total Ah (siklus) ke flash
  } else if (code < 0) {
    Serial.printf("[POST] Error: %s (cek SERVER_URL / IP laptop / firewall port 8000)\n",
                  HTTPClient::errorToString(code).c_str());
  } else if (code == 401) {
    Serial.println("[POST] API key tidak sama dengan config/app.php");
  } else if (code == 404) {
    Serial.println("[POST] UNIT_ID tidak ada di database dasbor");
  }
  http.end();
}

// ---------------------------------------------------------------------
void setup() {
  Serial.begin(115200);
  delay(500);
  Serial.println();
  Serial.println("=== Pantau Sepeda Listrik - ESP32 ===");

  prefs.begin("ebike", false);
  totalAh = prefs.getFloat("totalAh", 0);
  Serial.printf("[SIKLUS] Total Ah tersimpan: %.3f Ah -> %d siklus\n", totalAh, cycleCount());

  Wire.begin(21, 22);                       // SDA=21, SCL=22
  inaOk = ina.begin();
  if (!inaOk) {
    // Tidak menghentikan program: Wi-Fi & pengiriman tetap jalan agar
    // koneksi ke server bisa dites. Nilai tegangan/arus akan 0.
    Serial.println("[INA219] TIDAK terdeteksi (cek SDA=21, SCL=22, VCC, GND). Data tegangan/arus = 0");
  } else {
    Serial.println("[INA219] OK");
  }

  ds.begin();
  startWiFi();
  lastSample = millis();
}

void loop() {
  unsigned long now = millis();

  if (inaOk && now - lastSample >= 200) {            // sampling 5x per detik
    float dt = (now - lastSample) / 1000.0;
    lastSample = now;

    float shunt_mV = ina.getShuntVoltage_mV();
    float busV     = ina.getBusVoltage_V();           // tegangan di sisi VIN-
    lastVolt = busV + shunt_mV / 1000.0;              // tegangan sisi baterai (VIN+)
    lastAmps = (shunt_mV / SHUNT_OHMS) / 1000.0 * DISCHARGE_SIGN - CURRENT_OFFSET;
    if (fabs(lastAmps) < 0.02) lastAmps = 0;          // buang noise saat tanpa beban

    lastPower = lastVolt * fabs(lastAmps);            // Daya (W) = V x A

    if (lastAmps > 0) {                               // coulomb counting (arus keluar)
      float ah = lastAmps * dt / 3600.0;
      dischargedAh += ah;                             // kapasitas terpakai (per laporan)
      totalAh      += ah;                             // akumulasi untuk siklus
    }
    if (fabs(lastAmps) > ACTIVE_AMPS) activeSec += dt;

    // SoC hanya diperbarui saat beban ringan agar tidak terpengaruh voltage sag
    if (fabs(lastAmps) < 1.0) {
      float s = socFromCell(lastVolt / SERIES_CELLS);
      soc = socInit ? 0.98 * soc + 0.02 * s : s;
      socInit = true;
    }
  }

  if (now - lastSend >= SEND_MS) { lastSend = now; sendData(); }
}
