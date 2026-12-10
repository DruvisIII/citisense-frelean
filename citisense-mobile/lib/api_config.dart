// citisense-frelean copy: this app must NOT talk to the original CitiSense
// API (citisense-api-production.up.railway.app), because that one writes to
// the original database. Set newApiUrl to this copy's own API service.
const bool useRailway = true;

const String newApiUrl = 'https://CHANGE-ME-frelean-api.up.railway.app';

const String serverBaseUrl = useRailway
    ? newApiUrl
    : 'http://192.168.1.48/citisense';

const String apiBaseUrl = useRailway ? serverBaseUrl : '$serverBaseUrl/api';

const String imageBaseUrl = serverBaseUrl;
