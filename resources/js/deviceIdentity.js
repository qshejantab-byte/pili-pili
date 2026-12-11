/**
 * This device's identity (id and key from POST /devices). The API client sends it with every request
 * (X-Pili-Device) so the cloud applies this device's own print settings (Settings → Devices).
 */
let header = null;

export function setDeviceIdentity(device) {
    header = device?.id && device?.key ? `${device.id}.${device.key}` : null;
}

export function deviceHeader() {
    return header;
}
