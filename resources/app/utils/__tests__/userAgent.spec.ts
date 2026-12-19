// @vitest-environment node
import { describe, expect, it } from "vitest";
import { describeUserAgent } from "../userAgent.ts";

describe("describeUserAgent", () => {
    it.each([
        [
            "Chrome on Windows",
            "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
            "Chrome 131",
            "Windows"
        ],
        [
            "Edge on Windows, which also says Chrome",
            "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.2903.86",
            "Edge 131",
            "Windows"
        ],
        [
            "Opera on Linux",
            "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 OPR/115.0.0.0",
            "Opera 115",
            "Linux"
        ],
        [
            "Firefox on macOS",
            "Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:133.0) Gecko/20100101 Firefox/133.0",
            "Firefox 133",
            "macOS"
        ],
        [
            "Safari on macOS, which says neither Chrome nor Firefox",
            "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Safari/605.1.15",
            "Safari 18",
            "macOS"
        ],
        [
            "Safari on an iPhone, which says Mac OS X too",
            "Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Mobile/15E148 Safari/604.1",
            "Safari 18",
            "iOS"
        ],
        [
            "Chrome on an iPad",
            "Mozilla/5.0 (iPad; CPU OS 18_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0.6778.73 Mobile/15E148 Safari/604.1",
            "Chrome 131",
            "iPadOS"
        ],
        [
            "Firefox on an iPhone",
            "Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/133.0 Mobile/15E148 Safari/605.1.15",
            "Firefox 133",
            "iOS"
        ],
        [
            "Samsung Internet on Android, which says Linux and Chrome too",
            "Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/27.0 Chrome/125.0.0.0 Mobile Safari/537.36",
            "Samsung Internet 27",
            "Android"
        ],
        [
            "Chrome on ChromeOS, which says X11 and Linux",
            "Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
            "Chrome 131",
            "ChromeOS"
        ]
    ])("%s", (_case, userAgent, browser, os) => {
        expect(describeUserAgent(userAgent)).toEqual({ browser, os });
    });

    it("says nothing for a client that is no browser", () => {
        expect(describeUserAgent("curl/8.7.1")).toEqual({ browser: null, os: null });
    });

    it("says nothing without a browser string", () => {
        expect(describeUserAgent(null)).toEqual({ browser: null, os: null });
        expect(describeUserAgent("")).toEqual({ browser: null, os: null });
    });
});
