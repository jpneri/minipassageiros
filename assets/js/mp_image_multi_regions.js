/**
 * Regiões de clique (polígonos 0–1) para image_multi_points — alinhado a MiniPassageiros\Api\Service\ImageMultiRegions.
 */
(function (global) {
    var LEGACY_HALF = 0.04;

    function normalizeVertex(v) {
        if (!v || v.x === undefined || v.y === undefined) return null;
        var x = Number(v.x);
        var y = Number(v.y);
        if (x > 2 || y > 2) {
            x /= 745;
            y /= 329;
        }
        return { x: Math.max(0, Math.min(1, x)), y: Math.max(0, Math.min(1, y)) };
    }

    function legacyPointToPolygon(cx, cy, half) {
        half = half === undefined ? LEGACY_HALF : half;
        var x = Math.max(0, Math.min(1, cx));
        var y = Math.max(0, Math.min(1, cy));
        return [
            { x: Math.max(0, x - half), y: Math.max(0, y - half) },
            { x: Math.min(1, x + half), y: Math.max(0, y - half) },
            { x: Math.min(1, x + half), y: Math.min(1, y + half) },
            { x: Math.max(0, x - half), y: Math.min(1, y + half) }
        ];
    }

    function regionsFromCoordenadaCorreta(raw) {
        var dec = raw;
        if (typeof dec === 'string') {
            try {
                dec = JSON.parse(dec);
            } catch (e) {
                return [];
            }
        }
        // Um único ponto ou uma única região vêm como objeto (ex.: {"x":0.2,"y":0.4} ou {"polygon":[...]})
        // após json_encode em PHP — tem de ser tratado como lista de uma região.
        if (dec && typeof dec === 'object' && !Array.isArray(dec)) {
            if (Array.isArray(dec.polygon) || (dec.x !== undefined && dec.y !== undefined)) {
                dec = [dec];
            } else {
                return [];
            }
        }
        if (!Array.isArray(dec)) return [];
        var out = [];
        for (var i = 0; i < dec.length; i++) {
            var item = dec[i];
            if (!item || typeof item !== 'object') continue;
            if (Array.isArray(item.polygon) && item.polygon.length >= 3) {
                var poly = [];
                for (var k = 0; k < item.polygon.length; k++) {
                    var nv = normalizeVertex(item.polygon[k]);
                    if (nv) poly.push(nv);
                }
                if (poly.length >= 3) out.push(poly);
            } else if (item.x !== undefined && item.y !== undefined) {
                var nv2 = normalizeVertex(item);
                if (nv2) out.push(legacyPointToPolygon(nv2.x, nv2.y));
            }
        }
        return out;
    }

    function normalizeUserPoint(pt) {
        if (!pt || typeof pt !== 'object') return { x: 0, y: 0 };
        var x = Number(pt.x);
        var y = Number(pt.y);
        if (x > 2 || y > 2) {
            x /= 745;
            y /= 329;
        }
        return { x: Math.max(0, Math.min(1, x)), y: Math.max(0, Math.min(1, y)) };
    }

    function pointInPolygon(x, y, poly) {
        var n = poly.length;
        if (n < 3) return false;
        var inside = false;
        for (var i = 0, j = n - 1; i < n; j = i++) {
            var xi = poly[i].x;
            var yi = poly[i].y;
            var xj = poly[j].x;
            var yj = poly[j].y;
            var dy = yj - yi;
            if (dy === 0) dy = 1e-18;
            if ((yi > y) !== (yj > y) && x < ((xj - xi) * (y - yi)) / dy + xi) {
                inside = !inside;
            }
        }
        return inside;
    }

    function matchUserPointsToRegions(userPoints, regions) {
        regions = regions || [];
        var n = regions.length;
        if (n === 0) return (userPoints || []).length === 0;
        if (!Array.isArray(userPoints) || userPoints.length !== n) return false;
        var normalizedUsers = userPoints.map(normalizeUserPoint);
        var used = {};
        for (var ri = 0; ri < regions.length; ri++) {
            var region = regions[ri];
            var found = false;
            for (var j = 0; j < normalizedUsers.length; j++) {
                if (used[j]) continue;
                var u = normalizedUsers[j];
                if (pointInPolygon(u.x, u.y, region)) {
                    used[j] = true;
                    found = true;
                    break;
                }
            }
            if (!found) return false;
        }
        return Object.keys(used).length === normalizedUsers.length;
    }

    /**
     * @returns {{ matchedForRegion: boolean[], matchedUserForRegion: number[], used: Set }}
     */
    function assignUsersToRegions(userPoints, regions) {
        var matchedForRegion = regions.map(function () { return false; });
        var matchedUserForRegion = regions.map(function () { return -1; });
        var used = new Set();
        if (!Array.isArray(userPoints) || !regions.length) {
            return { matchedForRegion: matchedForRegion, matchedUserForRegion: matchedUserForRegion, used: used };
        }
        var normalizedUsers = userPoints.map(normalizeUserPoint);
        for (var ri = 0; ri < regions.length; ri++) {
            for (var j = 0; j < normalizedUsers.length; j++) {
                if (used.has(j)) continue;
                var u = normalizedUsers[j];
                if (pointInPolygon(u.x, u.y, regions[ri])) {
                    used.add(j);
                    matchedForRegion[ri] = true;
                    matchedUserForRegion[ri] = j;
                    break;
                }
            }
        }
        return { matchedForRegion: matchedForRegion, matchedUserForRegion: matchedUserForRegion, used: used };
    }

    /**
     * Centro geométrico da área do polígono (não a média dos vértices — importante para laços com pontos desiguais no contorno).
     */
    function polygonCentroid(poly) {
        if (!poly || !poly.length) return { x: 0.5, y: 0.5 };
        var n = poly.length;
        if (n === 1) return { x: +poly[0].x, y: +poly[0].y };
        if (n === 2) {
            return {
                x: (+poly[0].x + +poly[1].x) / 2,
                y: (+poly[0].y + +poly[1].y) / 2
            };
        }
        var twiceArea = 0;
        var cx = 0;
        var cy = 0;
        for (var i = 0; i < n; i++) {
            var j = (i + 1) % n;
            var x0 = +poly[i].x;
            var y0 = +poly[i].y;
            var x1 = +poly[j].x;
            var y1 = +poly[j].y;
            var cross = x0 * y1 - x1 * y0;
            twiceArea += cross;
            cx += (x0 + x1) * cross;
            cy += (y0 + y1) * cross;
        }
        if (Math.abs(twiceArea) < 1e-14) {
            var sx = 0;
            var sy = 0;
            for (var k = 0; k < n; k++) {
                sx += +poly[k].x;
                sy += +poly[k].y;
            }
            return {
                x: Math.max(0, Math.min(1, sx / n)),
                y: Math.max(0, Math.min(1, sy / n))
            };
        }
        var inv = 1 / (3 * twiceArea);
        return {
            x: Math.max(0, Math.min(1, cx * inv)),
            y: Math.max(0, Math.min(1, cy * inv))
        };
    }

    global.MpImageMultiRegions = {
        LEGACY_HALF: LEGACY_HALF,
        normalizeVertex: normalizeVertex,
        legacyPointToPolygon: legacyPointToPolygon,
        regionsFromCoordenadaCorreta: regionsFromCoordenadaCorreta,
        normalizeUserPoint: normalizeUserPoint,
        pointInPolygon: pointInPolygon,
        matchUserPointsToRegions: matchUserPointsToRegions,
        assignUsersToRegions: assignUsersToRegions,
        polygonCentroid: polygonCentroid
    };
})(typeof window !== 'undefined' ? window : this);
