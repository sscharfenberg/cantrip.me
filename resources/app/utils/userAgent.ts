/**
 * What a browser string says about the device a session runs on: the browser with its major
 * version, and the operating system — enough for a user to recognise "Firefox 133 on Windows" in
 * the dashboard's list of signed-in devices. No package: the list only has to tell a user's own
 * few devices apart, and the strings that matter are those of the browsers people use.
 *
 * Proper names, so never translated; null for what the string does not tell.
 */
export interface DeviceDescription {
    browser: string | null;
    os: string | null;
}

/**
 * Browsers by the token that names them, most specific first: Edge, Opera, Samsung Internet and
 * Vivaldi all also say "Chrome", and Chrome also says "Safari". The iOS builds name themselves
 * apart (CriOS, FxiOS, EdgiOS).
 */
const BROWSERS: [name: string, pattern: RegExp][] = [
    ["Edge", /\bEdg(?:e|A|iOS)?\/(\d+)/],
    ["Opera", /\b(?:OPR|OPT)\/(\d+)/],
    ["Samsung Internet", /\bSamsungBrowser\/(\d+)/],
    ["Vivaldi", /\bVivaldi\/(\d+)/],
    ["Firefox", /\b(?:Firefox|FxiOS)\/(\d+)/],
    ["Chromium", /\bChromium\/(\d+)/],
    ["Chrome", /\b(?:Chrome|CriOS)\/(\d+)/],
    ["Safari", /\bVersion\/(\d+)[\d.]*(?: Mobile\/\w+)? Safari\//]
];

/**
 * Operating systems, most specific first: an iPhone's string says "like Mac OS X", Android's says
 * "Linux", ChromeOS's says "X11".
 */
const SYSTEMS: [name: string, pattern: RegExp][] = [
    ["iPadOS", /\biPad\b/],
    ["iOS", /\b(?:iPhone|iPod)\b/],
    ["Android", /\bAndroid\b/],
    ["Windows", /\bWindows\b/],
    ["ChromeOS", /\bCrOS\b/],
    ["macOS", /\b(?:Macintosh|Mac OS X)\b/],
    ["Linux", /\bLinux\b/]
];

/**
 * Read the browser and operating system from a browser string.
 *
 * @param userAgent - The `User-Agent` a session last sent; null or empty when it sent none.
 */
export const describeUserAgent = (userAgent: string | null): DeviceDescription => {
    if (!userAgent) return { browser: null, os: null };
    const browser = BROWSERS.map(([name, pattern]) => {
        const match = pattern.exec(userAgent);
        return match ? `${name} ${match[1]}` : null;
    }).find(found => found !== null);
    const os = SYSTEMS.find(([, pattern]) => pattern.test(userAgent))?.[0];
    return { browser: browser ?? null, os: os ?? null };
};
