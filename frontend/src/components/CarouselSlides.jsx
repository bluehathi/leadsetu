import Icon from './icons';

export const MAX_SLIDES = 20;

/** Ordered Instagram carousel slides, or photos for one Facebook post, picked from Google Drive. */
export default function CarouselSlides({ slides, onChange, onAdd, isFacebook = false }) {
    const noun = isFacebook ? 'photo' : 'slide';
    const move = (from, to) => {
        const next = [...slides];
        next.splice(to, 0, next.splice(from, 1)[0]);
        onChange(next);
    };

    return (
        <div className="space-y-2 rounded-lg border border-gray-200 bg-white p-2.5">
            <div className="flex items-center justify-between gap-2">
                <span className="text-xs font-semibold text-gray-800">
                    {isFacebook ? 'Photos' : 'Carousel slides'} ({slides.length}/{MAX_SLIDES})
                </span>
                <button
                    type="button"
                    onClick={onAdd}
                    disabled={slides.length >= MAX_SLIDES}
                    className="btn btn-sm btn-secondary"
                >
                    + Add {noun}s
                </button>
            </div>
            <p className="text-xs text-gray-500">
                {isFacebook
                    ? 'Publishes all photos in one Facebook post.'
                    : `${slides.length < 2 ? 'Add at least 2 slides. ' : ''}Instagram crops every slide to the shape of the first one.`}
            </p>
            {slides.map((slide, i) => (
                <div key={`${slide.id}-${i}`} className="flex items-center gap-2 rounded-lg border border-gray-200 p-1.5 text-xs">
                    <span className="w-5 text-center font-semibold text-gray-500">{i + 1}</span>
                    {slide.thumbnail_url ? (
                        <img src={slide.thumbnail_url} alt="" className="h-10 w-10 shrink-0 rounded border object-cover" />
                    ) : (
                        <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded bg-gray-100">
                            <Icon name={slide.mime_type?.startsWith('video/') ? 'film' : 'image'} className="h-4 w-4 text-gray-500" />
                        </span>
                    )}
                    <span className="min-w-0 flex-1 truncate text-gray-800">{slide.name}</span>
                    <button type="button" aria-label={`Move ${noun} ${i + 1} up`} disabled={i === 0} onClick={() => move(i, i - 1)} className="btn btn-sm btn-secondary">
                        ↑
                    </button>
                    <button type="button" aria-label={`Move ${noun} ${i + 1} down`} disabled={i === slides.length - 1} onClick={() => move(i, i + 1)} className="btn btn-sm btn-secondary">
                        ↓
                    </button>
                    <button type="button" aria-label={`Remove ${noun} ${i + 1}`} onClick={() => onChange(slides.filter((_, x) => x !== i))} className="px-1 text-red-600 hover:underline">
                        Remove
                    </button>
                </div>
            ))}
        </div>
    );
}
