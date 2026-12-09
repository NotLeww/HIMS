let L;
let leafletLoad;

function ensureLeaflet() {
    leafletLoad ??= Promise.all([import('leaflet'), import('leaflet/dist/leaflet.css')])
        .then(([module]) => {
            L = module.default;
        }).catch((error) => {
            leafletLoad = null;
            throw error;
        });

    return leafletLoad;
}

// Dr. Jose N. Rodriguez Memorial Hospital and Sanitarium (DJNRMHS), Tala, Caloocan City
const HOSPITAL_COORDS = {
    lat: 14.7694,
    lng: 121.0695,
    name: 'Central Hospital Receiving Dock',
    address: 'DJNRMHS, Tala, Caloocan City',
};

const GEOCODE_CACHE_PREFIX = 'hims_geocode_v1:';

function normalizePhilippineAddress(raw) {
    return String(raw || '')
        .replace(/\bQ\.?\s*C\.?\b/gi, 'Quezon City')
        .replace(/\bBGY\.?\b/gi, 'Barangay')
        .replace(/\bBRGY\.?\b/gi, 'Barangay')
        .replace(/\bMNL\b/gi, 'Manila')
        .replace(/\s+/g, ' ')
        .trim();
}

function buildSearchCandidates(rawAddress) {
    const normalized = normalizePhilippineAddress(rawAddress);
    if (!normalized) return [];

    const candidates = [normalized];
    const parts = normalized.split(',').map((p) => p.trim()).filter(Boolean);

    if (parts.length >= 2) {
        candidates.push(parts.slice(1).join(', '));
    }
    if (parts.length >= 3) {
        candidates.push(parts.slice(-2).join(', '));
    }

    // Fallback by grabbing recognizable Metro Manila / Luzon city tokens if present
    const cityMatch = normalized.match(
        /(Quezon City|Caloocan|Manila|Makati|Taguig|Pasig|Mandaluyong|Paranaque|Parañaque|Las Pinas|Las Piñas|Marikina|Valenzuela|Malabon|Navotas|San Juan|Pasay|Muntinlupa|Antipolo|San Jose del Monte|Bulacan|Cavite|Laguna|Rizal|Pampanga|Cebu|Davao)/i
    );
    if (cityMatch) {
        candidates.push(`${cityMatch[1]}, Philippines`);
    }

    return [...new Set(candidates.map((c) => (/philippines/i.test(c) ? c : `${c}, Philippines`)))];
}

async function geocodeAddress(rawAddress) {
    const cacheKey = GEOCODE_CACHE_PREFIX + normalizePhilippineAddress(rawAddress).toLowerCase();
    try {
        const cached = localStorage.getItem(cacheKey);
        if (cached) {
            const parsed = JSON.parse(cached);
            if (parsed && typeof parsed.lat === 'number' && typeof parsed.lng === 'number') {
                return parsed;
            }
        }
    } catch {
        // Ignore storage restrictions
    }

    const candidates = buildSearchCandidates(rawAddress);
    for (const query of candidates) {
        try {
            const url = `https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=ph&q=${encodeURIComponent(query)}`;
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            if (!response.ok) continue;
            const results = await response.json();
            if (Array.isArray(results) && results.length > 0) {
                const hit = {
                    lat: parseFloat(results[0].lat),
                    lng: parseFloat(results[0].lon),
                    displayName: results[0].display_name || query,
                    approximate: query !== candidates[0],
                };
                try {
                    localStorage.setItem(cacheKey, JSON.stringify(hit));
                } catch {
                    // Ignore quota errors
                }
                return hit;
            }
        } catch {
            // Continue trying next candidate
        }
    }

    return null;
}

function haversineKm(lat1, lng1, lat2, lng2) {
    const toRad = (deg) => (deg * Math.PI) / 180;
    const R = 6371;
    const dLat = toRad(lat2 - lat1);
    const dLng = toRad(lng2 - lng1);
    const a =
        Math.sin(dLat / 2) ** 2 +
        Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLng / 2) ** 2;
    return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
}

async function fetchDrivingRoute(pickup, dropoff) {
    try {
        const url = `https://router.project-osrm.org/route/v1/driving/${pickup.lng},${pickup.lat};${dropoff.lng},${dropoff.lat}?overview=full&geometries=geojson`;
        const response = await fetch(url, { headers: { Accept: 'application/json' } });
        if (!response.ok) return null;
        const data = await response.json();
        const route = data?.routes?.[0];
        if (!route?.geometry?.coordinates?.length) return null;

        return {
            latLngs: route.geometry.coordinates.map(([lng, lat]) => [lat, lng]),
            distanceKm: route.distance / 1000,
            durationMin: Math.max(1, Math.round(route.duration / 60)),
            isRoadRoute: true,
        };
    } catch {
        return null;
    }
}

function createPinIcon(type) {
    const isPickup = type === 'pickup';
    const bg = isPickup ? '#15803d' : '#316fa0';
    const ring = isPickup ? 'rgba(21, 128, 61, 0.28)' : 'rgba(49, 111, 160, 0.28)';
    const label = isPickup ? 'P' : 'H';

    return L.divIcon({
        className: 'hims-route-pin',
        html: `
            <div style="position:relative;display:flex;align-items:center;justify-content:center;width:34px;height:34px;">
                <span style="position:absolute;inset:0;border-radius:9999px;background:${ring};"></span>
                <span style="position:relative;display:flex;align-items:center;justify-content:center;width:24px;height:24px;border-radius:9999px;background:${bg};color:#fff;font-weight:700;font-size:11px;border:2px solid #fff;box-shadow:0 2px 6px rgba(15,23,42,0.35);">${label}</span>
            </div>
        `,
        iconSize: [34, 34],
        iconAnchor: [17, 17],
        popupAnchor: [0, -16],
    });
}

export function registerPickupRouteMap(Alpine) {
    Alpine.data('himsPickupRouteMap', (config = {}) => ({
        address: config.address || '',
        supplierName: config.supplierName || 'Supplier Pickup Point',
        destinationName: config.destinationName || HOSPITAL_COORDS.name,
        destinationAddress: config.destinationAddress || HOSPITAL_COORDS.address,
        loading: false,
        resolved: false,
        approximate: false,
        distanceText: '',
        etaText: '',
        statusMessage: '',
        map: null,
        layerGroup: null,
        resizeObserver: null,
        visibilityObserver: null,
        mapLoading: false,
        requestNonce: 0,

        init() {
            this.$nextTick(() => {
                if (typeof IntersectionObserver === 'undefined') {
                    this.initMap();
                    return;
                }

                this.visibilityObserver = new IntersectionObserver((entries) => {
                    if (!entries.some((entry) => entry.isIntersecting)) return;
                    this.visibilityObserver?.disconnect();
                    this.visibilityObserver = null;
                    this.initMap();
                });
                this.visibilityObserver.observe(this.$el);
            });
        },

        destroy() {
            this.visibilityObserver?.disconnect();
            this.visibilityObserver = null;
            if (this.resizeObserver) {
                this.resizeObserver.disconnect();
                this.resizeObserver = null;
            }
            if (this.map) {
                this.map.remove();
                this.map = null;
            }
        },

        async initMap() {
            const container = this.$refs.mapCanvas;
            if (!container || this.map || this.mapLoading) return;

            this.mapLoading = true;
            this.loading = true;
            try {
                await ensureLeaflet();
            } catch {
                this.statusMessage = 'Route map unavailable. Use Open in Maps instead.';
                this.mapLoading = false;
                this.loading = false;
                return;
            }
            this.mapLoading = false;
            if (!this.$el.isConnected || this.map) return;

            this.map = L.map(container, {
                center: [HOSPITAL_COORDS.lat, HOSPITAL_COORDS.lng],
                zoom: 12,
                zoomControl: true,
                scrollWheelZoom: false,
                attributionControl: true,
            });

            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; OpenStreetMap contributors',
                maxZoom: 19,
            }).addTo(this.map);

            this.layerGroup = L.layerGroup().addTo(this.map);
            this.renderHospitalOnly();
            if (this.address) this.updateRoute(this.address, this.supplierName);
            else this.loading = false;

            if (typeof ResizeObserver !== 'undefined') {
                this.resizeObserver = new ResizeObserver(() => {
                    if (this.map) {
                        this.map.invalidateSize({ animate: false });
                    }
                });
                this.resizeObserver.observe(container);
            }
        },

        renderHospitalOnly() {
            if (!this.layerGroup || !this.map) return;
            this.layerGroup.clearLayers();
            L.marker([HOSPITAL_COORDS.lat, HOSPITAL_COORDS.lng], { icon: createPinIcon('dropoff') })
                .bindPopup(`<strong>${this.escapeHtml(this.destinationName)}</strong><br>${this.escapeHtml(this.destinationAddress)}`)
                .addTo(this.layerGroup);
            this.map.setView([HOSPITAL_COORDS.lat, HOSPITAL_COORDS.lng], 13);
        },

        async updateRoute(newAddress, newSupplierName = null) {
            this.address = (newAddress || '').trim();
            if (newSupplierName !== null) {
                this.supplierName = newSupplierName || 'Supplier Pickup Point';
            }

            const nonce = ++this.requestNonce;
            this.distanceText = '';
            this.etaText = '';
            this.resolved = false;
            this.approximate = false;
            this.statusMessage = '';

            if (!this.map) return;

            if (!this.address) {
                this.loading = false;
                this.statusMessage = 'No supplier pickup address recorded yet.';
                this.renderHospitalOnly();
                return;
            }

            this.loading = true;

            const pickup = await geocodeAddress(this.address);
            if (nonce !== this.requestNonce) return;

            if (!pickup) {
                this.loading = false;
                this.statusMessage = 'Pin unavailable on OSM — use Open in Maps to verify exact street.';
                this.renderHospitalOnly();
                return;
            }

            const roadRoute = await fetchDrivingRoute(pickup, HOSPITAL_COORDS);
            if (nonce !== this.requestNonce) return;

            this.loading = false;
            this.resolved = true;
            this.approximate = Boolean(pickup.approximate);
            this.statusMessage = pickup.approximate ? 'Approximate area pin based on supplier city/barangay.' : '';

            if (!this.layerGroup || !this.map) return;
            this.layerGroup.clearLayers();

            if (roadRoute) {
                // MoveIt / Angkas-style glowing road polyline
                L.polyline(roadRoute.latLngs, {
                    color: '#71d692',
                    weight: 8,
                    opacity: 0.3,
                    lineCap: 'round',
                }).addTo(this.layerGroup);

                L.polyline(roadRoute.latLngs, {
                    color: '#15803d',
                    weight: 4,
                    opacity: 0.95,
                    lineCap: 'round',
                }).addTo(this.layerGroup);

                this.distanceText = `${roadRoute.distanceKm.toFixed(1)} km`;
                this.etaText = `~${roadRoute.durationMin} min drive`;
            } else {
                const km = haversineKm(pickup.lat, pickup.lng, HOSPITAL_COORDS.lat, HOSPITAL_COORDS.lng);
                L.polyline(
                    [
                        [pickup.lat, pickup.lng],
                        [HOSPITAL_COORDS.lat, HOSPITAL_COORDS.lng],
                    ],
                    { color: '#15803d', weight: 3.5, dashArray: '6 8', opacity: 0.9 }
                ).addTo(this.layerGroup);

                this.distanceText = `~${km.toFixed(1)} km`;
                this.etaText = `~${Math.max(5, Math.round((km / 24) * 60))} min est.`;
            }

            L.marker([pickup.lat, pickup.lng], { icon: createPinIcon('pickup') })
                .bindPopup(`<strong>Pickup · ${this.escapeHtml(this.supplierName)}</strong><br>${this.escapeHtml(this.address)}`)
                .addTo(this.layerGroup);

            L.marker([HOSPITAL_COORDS.lat, HOSPITAL_COORDS.lng], { icon: createPinIcon('dropoff') })
                .bindPopup(`<strong>Drop-off · ${this.escapeHtml(this.destinationName)}</strong><br>${this.escapeHtml(this.destinationAddress)}`)
                .addTo(this.layerGroup);

            const bounds = L.latLngBounds(
                [pickup.lat, pickup.lng],
                [HOSPITAL_COORDS.lat, HOSPITAL_COORDS.lng]
            );

            this.$nextTick(() => {
                if (this.map) {
                    this.map.invalidateSize({ animate: false });
                    this.map.fitBounds(bounds, { padding: [36, 36], maxZoom: 15 });
                }
            });
        },

        googleMapsUrl() {
            const origin = encodeURIComponent(normalizePhilippineAddress(this.address) || this.supplierName);
            return `https://www.google.com/maps/dir/?api=1&origin=${origin}&destination=${HOSPITAL_COORDS.lat},${HOSPITAL_COORDS.lng}&travelmode=driving`;
        },

        escapeHtml(str) {
            return String(str || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        },
    }));
}
