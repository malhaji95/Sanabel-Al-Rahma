/*
 | T-251 — «يدمج الاسم والعبارة والشعار والرمز داخل التصميم بمقاس
 | 1200 × 675 … تصبح البطاقة جاهزة للتنزيل والمشاركة عبر واتساب»,
 | 4 November.
 |
 | Composed in the browser rather than on the server, for one reason:
 | Arabic. GD is the only image library on the box, and it draws glyphs
 | one after another with no shaping and no bidirectional ordering, so
 | «سنابل الوفاء» would come out as disconnected letters in the wrong
 | order. A canvas shapes Arabic correctly because a browser is a text
 | engine, and it costs no package, no headless browser on the server and
 | no CPU per card. Everything drawn here comes from the server: the
 | artwork, the two names, the reference and the QR matrix.
 |
 | The page itself still shows the card without any of this, so a browser
 | with no JavaScript loses the download and nothing else.
 |
 | T-464 — what it draws now is not 1200 × 675. Since T-462 the download is
 | the design whole at 1200 × 675, the recipient's name in its blank, and
 | under it a white band with the sentence and the amount, then the
 | association's strip: 1200 × 905, or 1200 × 945 when the amount is shown.
 */
(function () {
    const node = document.getElementById('gift-data');
    const button = document.getElementById('gift-download');

    if (!node || !button) {
        return;
    }

    const data = JSON.parse(node.textContent);

    const WIDTH = 1200;
    const ART = 675;
    const STRIP = 150;

    function drawQr(ctx, matrix, x, y, side) {
        const modules = matrix.length;
        const quiet = 2;
        const unit = side / (modules + quiet * 2);

        ctx.fillStyle = '#ffffff';
        ctx.fillRect(x, y, side, side);
        ctx.fillStyle = '#000000';

        for (let row = 0; row < modules; row++) {
            for (let column = 0; column < modules; column++) {
                if (matrix[row][column]) {
                    ctx.fillRect(
                        x + (column + quiet) * unit,
                        y + (row + quiet) * unit,
                        Math.ceil(unit),
                        Math.ceil(unit)
                    );
                }
            }
        }
    }

    function line(ctx, text, x, y, font, colour, align) {
        if (!text) {
            return;
        }

        ctx.font = font;
        ctx.fillStyle = colour;
        ctx.textAlign = align || 'center';
        ctx.direction = 'rtl';
        ctx.fillText(text, x, y);
    }

    function load(src) {
        return new Promise((resolve, reject) => {
            const image = new Image();
            image.crossOrigin = 'anonymous';
            image.onload = () => resolve(image);
            image.onerror = reject;
            image.src = src;
        });
    }

    /*
     | T-462 — the largest bold letter, from `size` down to half of it, at
     | which `text` is no wider than `width`. A long name is drawn smaller
     | rather than run over the artwork or off the edge of the card.
     */
    function fitted(ctx, text, size, width) {
        const smallest = Math.max(12, Math.round(size * 0.5));

        ctx.font = 'bold ' + size + 'px Tajawal, sans-serif';

        while (size > smallest && ctx.measureText(text).width > width) {
            size--;
            ctx.font = 'bold ' + size + 'px Tajawal, sans-serif';
        }

        return ctx.font;
    }

    /*
     | T-464 — a name still wider than `width` at the smallest letter is cut
     | to fit and ends in «…», as the page cuts it, rather than run past the
     | blank. Measured in the font `fitted` left on the context.
     */
    function clipped(ctx, text, width) {
        if (ctx.measureText(text).width <= width) {
            return text;
        }

        const letters = Array.from(text);

        while (letters.length > 0 && ctx.measureText(letters.join('').trimEnd() + '…').width > width) {
            letters.pop();
        }

        return letters.join('').trimEnd() + '…';
    }

    /*
     | T-462 — the recipient's name in the design's own blank, «إلى الغالي:
     | ____». The server says where the blank is and how large a letter it
     | takes; the canvas measures the real width.
     */
    function drawName(ctx, name, slot) {
        if (!name || !slot) {
            return;
        }

        const font = fitted(ctx, name, slot.size, slot.width);

        line(ctx, clipped(ctx, name, slot.width), slot.x, slot.y, font, '#1b1b1b');
    }

    async function compose() {
        // T-462 — the artwork whole, then the names and the amount under it,
        // then the association's strip: the card as its own page shows it.
        // Before, a white box and the strip were laid over the artwork's foot
        // and hid the association's own words.
        const band = data.amount ? 120 : 80;
        const top = ART + band;
        const height = top + STRIP;

        const canvas = document.createElement('canvas');
        canvas.width = WIDTH;
        canvas.height = height;

        const ctx = canvas.getContext('2d');
        ctx.textBaseline = 'middle';

        const art = await load(data.art);

        ctx.drawImage(art, 0, 0, WIDTH, ART);
        drawName(ctx, data.recipient, data.slot);

        // The two names, and the amount where the giver chose to show it.
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, ART, WIDTH, band);

        line(ctx, data.line, WIDTH / 2, ART + (data.amount ? 42 : band / 2), fitted(ctx, data.line, 32, WIDTH - 120), '#1b1b1b');
        line(ctx, data.amount, WIDTH / 2, ART + 88, 'bold 28px Tajawal, sans-serif', data.accent);

        // The association's strip: its marks in the middle, the formal
        // details on one side and the verification code on the other.
        ctx.fillStyle = data.accent;
        ctx.fillRect(0, top, WIDTH, STRIP);

        const middle = top + STRIP / 2;

        // The association's own mark above its name, as their own drawing
        // of 4 November puts it. A mark that will not load is simply not
        // drawn: the card is still the association's card without it.
        try {
            const logo = await load(data.logo);
            const logoWidth = (logo.width / logo.height) * 44;

            ctx.drawImage(logo, WIDTH / 2 - logoWidth / 2, top + 8, logoWidth, 44);
        } catch (ignored) {
            // nothing
        }

        line(ctx, data.association, WIDTH / 2, middle + 16, 'bold 30px Tajawal, sans-serif', '#ffffff');
        line(ctx, data.tagline, WIDTH / 2, middle + 50, '20px Tajawal, sans-serif', 'rgba(255,255,255,.9)');

        // T-255 — the legal name first, then the number it was granted
        // under, then the card's own reference.
        line(ctx, data.legal, WIDTH - 60, middle - 42, 'bold 21px Tajawal, sans-serif', '#ffffff', 'right');
        line(ctx, data.website, WIDTH - 60, middle - 12, '19px Tajawal, sans-serif', 'rgba(255,255,255,.9)', 'right');
        line(ctx, data.licence, WIDTH - 60, middle + 18, '19px Tajawal, sans-serif', 'rgba(255,255,255,.9)', 'right');
        line(ctx, data.reference, WIDTH - 60, middle + 48, '19px Tajawal, sans-serif', 'rgba(255,255,255,.9)', 'right');

        drawQr(ctx, data.qr, 60, top + 16, 90);
        line(ctx, data.scan, 165, middle + 10, '18px Tajawal, sans-serif', 'rgba(255,255,255,.9)', 'left');

        return canvas;
    }

    button.addEventListener('click', async function () {
        button.disabled = true;

        try {
            // The web font has to be in before a single glyph is drawn, or
            // the canvas falls back to a face that may not carry Arabic.
            if (document.fonts && document.fonts.ready) {
                await document.fonts.ready;
            }

            const canvas = await compose();

            canvas.toBlob(function (blob) {
                const url = URL.createObjectURL(blob);
                const link = document.createElement('a');

                link.href = url;
                link.download = data.file;
                link.click();

                URL.revokeObjectURL(url);
            }, 'image/png');
        } finally {
            button.disabled = false;
        }
    });
})();
