export const Image = ({ props }) => {
    const { classNameBase, postId, pageData, imageSize, focalPoint, useMediaFocusPoint } = props;

    if (
        postId &&
        pageData &&
        pageData?.featured_image?.media_details?.sizes?.[imageSize]?.source_url
    ) {
        // The same rule as on the frontend (render.php): the block's own focal point, unless
        // "Use media library default" is on. Then the focus point set on the image with the
        // Media Focus Point plugin is used, and the block's for images which have none.
        const blockFocusPoint = focalPoint
            ? `${focalPoint.x * 100}% ${focalPoint.y * 100}%`
            : 'center center';
        const objectPosition = useMediaFocusPoint
            ? pageData.featured_image.focus_point || blockFocusPoint
            : blockFocusPoint;

        return (
            <figure className={`${classNameBase}__figure`}>
                <img
                    style={{ objectPosition }}
                    className={`${classNameBase}__image`}
                    src={pageData.featured_image.media_details.sizes?.[imageSize].source_url}
                    alt={pageData.featured_image.alt_text || ''}
                    width={pageData.featured_image.media_details.sizes?.[imageSize].width}
                    height={pageData.featured_image.media_details.sizes?.[imageSize].height}
                />
            </figure>
        );
    }

    return <figure className={`${classNameBase}__figure ${classNameBase}__figure--empty`} />;
};
