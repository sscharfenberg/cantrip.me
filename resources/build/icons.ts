/******************************************************************************
 * merge svg icon files into a single svg file with symbols
 * CLI options
 * -v verbose output
 * -w watch files for changes
 * -i inline SVG, defaults to false (true = no XML prolog / DOCTYPE and no xmlns:xlink)
 *****************************************************************************/
import fs from "node:fs";
import path from "node:path";
import { argv, cwd, exit, hrtime } from "node:process";
import { styleText } from "node:util";
import processAgs from "minimist";
import { type CustomPlugin, optimize } from "svgo";
const args = processAgs(argv.slice(2));
const PROJECTROOT: string = fs.realpathSync(cwd());
const ICONS_DIR: string = path.resolve(PROJECTROOT, "resources/app/assets/icons");
const INLINE: boolean = args.i || false; // true = no XML prolog, DOCTYPE or xmlns:xlink
const OUT_DIR: string = path.resolve(PROJECTROOT, "storage/app/public");
const OUT_PATH: string = path.resolve(OUT_DIR, "sprite.svg");

/** The sprite's root attributes: a class to find it by, and hidden from assistive tech wherever it is pasted. */
const SPRITE_ATTRIBUTES = 'class="icon-sprite" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"';

/** What a standalone sprite file opens with — and what HTML refuses, which is why the inline sprite has none. */
const STANDALONE_PROLOG =
    '<?xml version="1.0" encoding="UTF-8"?>' +
    '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">';

/** the global prefix for all icon log messages */
const logPrefix: string | false = !args.w && styleText(["bgCyan", "black"], "[" + styleText("italic", "icons") + "]");

/** info prefix for all icon log messages */
const infoPrefix: string = styleText(["bgWhiteBright", "black"], " 🧐 nfo ");

/** debug prefix for all icon log messages */
const debugPrefix: string = styleText(["bgYellow", "black"], " 😏 dbg ");

/** error prefix for all icon log messages */
const errorPrefix: string = styleText(["bgRed", "white"], " 🫣 err ");

/** log object with [info|debug|error] methods */
const log = {
    info: (text: string): void => {
        let msg = "";
        if (!args.w) msg += logPrefix;
        console.log(`${msg}${infoPrefix} ${styleText("whiteBright", text)}`);
    },
    debug: (text: string): void => {
        let msg = "";
        if (!args.w) msg += logPrefix;
        console.log(`${msg}${debugPrefix} ${styleText("yellowBright", text)}`);
    },
    error: (text: string): void => {
        let msg = "";
        if (!args.w) msg += logPrefix;
        console.log(`${msg}${errorPrefix} ${styleText("redBright", text)}`);
    }
};

/**
 * An svgo plugin that turns an icon's root `<svg>` into the sprite's `<symbol id="…">`.
 *
 * Of the root's attributes only `viewBox` survives: it is the coordinate system `<use>` scales
 * the icon by. Dimensions and `xmlns` describe a standalone file, and an accessible name would
 * sit inside a sprite that is `aria-hidden` — the `<svg>` a reader meets is Icon.vue's. Every
 * element below the root loses its `style` attribute, because an inline `fill` would beat the
 * `fill: currentcolor` `_icons.scss` gives each icon. Only the DOCUMENT's root is converted; an `<svg>`
 * nested inside an icon stays one.
 */
export const toSymbol = (id: string): CustomPlugin => ({
    name: "toSymbol",
    fn: () => ({
        element: {
            enter: (node, parentNode) => {
                if (parentNode.type === "root" && node.name === "svg") {
                    const { viewBox } = node.attributes;
                    node.name = "symbol";
                    node.attributes = viewBox === undefined ? { id } : { id, viewBox };
                } else {
                    delete node.attributes.style;
                }
            }
        }
    })
});

/**
 * Optimise one icon file and return it as a `<symbol>`, ready for the sprite.
 *
 * Two svgo runs rather than one plugin list, on purpose: the default preset's `removeHiddenElems`
 * deletes a `<symbol>` that nothing in its document `<use>`s, and in a one-icon document nothing
 * does — so a single run returns an empty string. The optimisation runs first, the conversion
 * alone after it.
 */
export const iconToSymbol = (id: string, source: string): string =>
    optimize(optimize(source, { multipass: true }).data, { plugins: [toSymbol(id)] }).data;

/**
 * Join the symbols into the sprite document. The inline form — what `npm run icons` writes and
 * app.blade.php pastes into every page — is the bare `<svg>`. The standalone form adds the XML
 * prolog and declares `xmlns:xlink`: each symbol has lost its own root, so an `xlink:href` inside
 * one would otherwise be an undeclared prefix to an XML parser (HTML's parser knows it already).
 */
export const buildSprite = (symbols: string[], inline: boolean): string => {
    const attributes = inline ? SPRITE_ATTRIBUTES : `${SPRITE_ATTRIBUTES} xmlns:xlink="http://www.w3.org/1999/xlink"`;
    const sprite = `<svg ${attributes}>${symbols.join("")}</svg>`;
    return inline ? sprite : STANDALONE_PROLOG + sprite;
};

/** read directory and get filenames of svg files */
const getSvgFileNames = (): string[] => {
    const fileNames = fs.readdirSync(ICONS_DIR).filter(file => file.endsWith(".svg"));
    if (fileNames.length > 0) return fileNames;
    return [];
};

/** write sprite to disk */
const writeSpriteToDisk = (data: string, length: number, start: bigint): void => {
    if (!fs.existsSync(OUT_DIR)) {
        if (args.v) log.info(`creating output directory ${styleText("yellow", path.basename(OUT_DIR))}`);
        fs.mkdirSync(OUT_DIR);
    }
    log.info(`writing icon sprite with ${styleText(["bgRed", "white"], " " + length + " ")} symbols`);
    fs.writeFile(OUT_PATH, data, err => {
        if (err) {
            log.error(err.message);
            exit(1);
        } else {
            log.info(styleText(["bgGreenBright", "black"], " 🥳 success! "));
            const end = hrtime.bigint();
            log.debug(
                `processing took ${styleText(["bgYellow", "black"], " " + formatHrTime(end - start) + " ")} seconds.`
            );
        }
    });
};

/** format HrTime in a human-readable format */
const formatHrTime = (time: bigint): string => {
    return (Number(time) / 1000000000).toFixed(3);
};

/** event handler for firing a watch event */
const onIconChanged = (event: string, fileName: string | null): void => {
    log.info(`file ${styleText(["bgYellow", "black"], " " + fileName + " ")} triggered watcher`);
    createIconSprite();
};

/**
 * watch icon files for changes
 * once triggered, the watcher is killed and one second later resurrected
 * there are two reasons for this:
 * 1) depending on the OS, the watch function is triggered twice - once with "change", once with "rename"
 * 2) if more than one file is copied into the watched directory, the watcher gets triggered once per file.
 */
const watch = (): void => {
    const watcher = fs.watch(ICONS_DIR, { recursive: true }, (event, filename) => {
        watcher.close(); // first, kill the watcher so the event only triggers once.
        onIconChanged(event, filename); // event handler for the watch event
        setTimeout(watch, 1000); // resurrect the watcher after 1s
    });
};

/**
 * Build the sprite from every icon in the icons folder and write it to disk. Each symbol is
 * named after its file (`play.svg` → `#play`), the name `<Icon name="play" />` reaches it by.
 * Exits without writing when the folder holds no icons, leaving any earlier sprite in place.
 */
export const createIconSprite = (): void => {
    const svgFiles = getSvgFileNames();
    const time = hrtime.bigint();
    log.info("preparing svg icon sprite sheet.");
    if (args.v) log.info(`found ${styleText(["bgRed", "white"], " " + svgFiles.length + " ")} svg icon files`);
    if (svgFiles.length === 0) exit(0);
    const symbols = svgFiles.map(svgFile => {
        const id = svgFile.replace(/\.[^/.]+$/, "");
        if (args.v) log.debug(id); // verbose output of icon id
        return iconToSymbol(id, fs.readFileSync(path.join(ICONS_DIR, svgFile), { encoding: "utf8" }));
    });
    writeSpriteToDisk(buildSprite(symbols, INLINE), svgFiles.length, time);
};

/**
 * main script execution via node resources/build/icons.ts — only when run directly, so the unit
 * test can import the exports without writing a sprite.
 */
if (import.meta.main) {
    if (args.v) log.debug("verbose output selected");
    if (args.w) log.debug("watch option selected");
    if (args.i) log.debug("inline option selected");
    if (args.w) {
        log.info(`watching icon directory for changes ʕ•ᴥ•ʔ`);
        watch();
    } else {
        createIconSprite();
    }
}
