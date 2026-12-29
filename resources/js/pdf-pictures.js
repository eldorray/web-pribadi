/** Part of a page that pictures must cover together to be worth a look. */
const PICTURE_SHARE = 0.025;
/** The strip at the top of page one where a letterhead has its logo. */
const LETTERHEAD = 0.18;
/** Points; shorter slanted strokes are rounded corners and ornaments. */
const STROKE = 15;

const multiply = (m, n) => [
    m[0] * n[0] + m[2] * n[1], m[1] * n[0] + m[3] * n[1],
    m[0] * n[2] + m[2] * n[3], m[1] * n[2] + m[3] * n[3],
    m[0] * n[4] + m[2] * n[5] + m[4], m[1] * n[4] + m[3] * n[5] + m[5],
];
const place = (m, x, y) => [m[0] * x + m[2] * y + m[4], m[1] * x + m[3] * y + m[5]];

/**
 * Whether a page shows a photo, or a drawing such as a chart, a diagram or a
 * figure in an exam, judged by its drawing instructions. Borders, underlines
 * and shaded cells of a table are none.
 */
export function hasPicture(OPS, { fnArray, argsArray }, [left, bottom, right, top], isFirst) {
    const area = Math.max(1, (right - left) * (top - bottom));
    const letterhead = isFirst ? top - (top - bottom) * LETTERHEAD : Infinity;
    const stack = [];
    let matrix = [1, 0, 0, 1, 0, 0];
    let photos = 0;
    let strokes = 0;
    let slivers = 0;
    // Bars of a chart stand on one line and differ in length.
    const bars = new Map();

    const addPhoto = (width, height) => {
        // A pixel or two, stretched, is a shade or a line.
        if (width < 8 || height < 8) return;

        const corners = [[0, 0], [1, 0], [0, 1], [1, 1]].map(([x, y]) => place(matrix, x, y));
        if (Math.min(...corners.map(([, y]) => y)) >= letterhead) return;

        photos += Math.min(area, Math.abs(matrix[0] * matrix[3] - matrix[1] * matrix[2]));
    };

    const addBar = (edge, from, length, thickness) => {
        if (length < STROKE || thickness < 4) return;

        const key = `${edge}${Math.round(from)}`;
        if (!bars.has(key)) bars.set(key, new Set());
        bars.get(key).add(Math.round(length / 3));
    };

    const addPath = (paint, data) => {
        const filled = paint !== OPS.stroke && paint !== OPS.closeStroke;
        let from = [0, 0];
        let start = from;
        let corners = [];

        const lineTo = (to) => {
            const across = Math.abs(to[0] - from[0]);
            const up = Math.abs(to[1] - from[1]);

            if (across > 0.7 && up > 0.7 && Math.min(from[1], to[1]) < letterhead) {
                Math.hypot(across, up) >= STROKE ? strokes++ : slivers++;
            }

            from = to;
            corners.push(to);
        };
        const finish = () => {
            const xs = corners.map(([x]) => x);
            const ys = corners.map(([, y]) => y);
            const width = Math.max(...xs) - Math.min(...xs);
            const height = Math.max(...ys) - Math.min(...ys);

            if (filled && corners.length >= 4 && corners.length <= 5 && Math.min(...ys) < letterhead) {
                addBar('y', Math.min(...ys), height, width);
                addBar('x', Math.min(...xs), width, height);
            }

            corners = [];
        };

        for (let i = 0; i < data.length;) {
            switch (data[i++]) {
                case 0: // moveTo
                    finish();
                    from = start = place(matrix, data[i++], data[i++]);
                    corners.push(from);
                    break;
                case 1: // lineTo
                    lineTo(place(matrix, data[i++], data[i++]));
                    break;
                case 2: // curveTo
                    i += 4;
                    lineTo(place(matrix, data[i++], data[i++]));
                    break;
                case 3: // quadraticCurveTo
                    i += 2;
                    lineTo(place(matrix, data[i++], data[i++]));
                    break;
                case 4: // closePath
                    if (Math.hypot(start[0] - from[0], start[1] - from[1]) > 0.7) lineTo(start);
                    break;
                default:
                    return;
            }
        }

        finish();
    };

    fnArray.forEach((operation, index) => {
        const args = argsArray[index];

        switch (operation) {
            case OPS.save:
                stack.push(matrix);
                break;
            case OPS.restore:
            case OPS.paintFormXObjectEnd:
                matrix = stack.pop() ?? matrix;
                break;
            case OPS.transform:
                matrix = multiply(matrix, args);
                break;
            case OPS.paintFormXObjectBegin:
                stack.push(matrix);
                if (args?.[0]) matrix = multiply(matrix, args[0]);
                break;
            case OPS.paintImageXObject:
                addPhoto(args[1], args[2]);
                break;
            case OPS.paintInlineImageXObject:
            case OPS.paintImageMaskXObject:
                addPhoto(args[0]?.width ?? 0, args[0]?.height ?? 0);
                break;
            case OPS.constructPath:
                // endPath paints nothing: it only sets where to clip.
                if (args[0] !== OPS.endPath && args[1]?.[0]) addPath(args[0], args[1][0]);
                break;
            default:
        }
    });

    return photos >= area * PICTURE_SHARE
        || strokes >= 2
        || slivers >= 40
        || Array.from(bars.values()).some((lengths) => lengths.size >= 3);
}
