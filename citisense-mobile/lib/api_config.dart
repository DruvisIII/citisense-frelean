// citisense-frelean copy: this app must NOT talk to the original CitiSense
// API (citisense-api-production.up.railway.app), because that one writes to
// the original database. It talks only to this copy's own API service.
//
// Set the copy's API address in ONE of these two ways:
//   1. Replace the address below with your new Railway API address, e.g.
//      'https://citisense-frelean-api-production.up.railway.app'
//      (no slash at the end), or
//   2. leave it and pass it when building, without editing this file:
//      flutter build apk --dart-define=API_URL=https://<your-new-api>.up.railway.app
const bool useRailway = true;

const String newApiUrl = String.fromEnvironment(
  'API_URL',
  defaultValue: 'https://api-production-e546e39f.up.railway.app',
);

const String serverBaseUrl = useRailway
    ? newApiUrl
    : 'http://192.168.1.48/citisense';

const String apiBaseUrl = useRailway ? serverBaseUrl : '$serverBaseUrl/api';

const String imageBaseUrl = serverBaseUrl;
