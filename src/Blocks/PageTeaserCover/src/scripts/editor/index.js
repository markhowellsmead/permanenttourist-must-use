import { getBlockDefaultClassName, registerBlockType } from '@wordpress/blocks';
import { InspectorControls, RichText, useBlockProps, useSettings } from '@wordpress/block-editor';
import {
    FocalPointPicker,
    PanelBody,
    PanelRow,
    SelectControl,
    Spinner,
    ToggleControl,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { _x } from '@wordpress/i18n';
import { Image } from './_image.js';
import { contentStylesCalc, outerStylesCalc, innerStylesCalc } from './_styles.js';

import block_json from '../../../block.json';
const { name: block_name } = block_json;

const classNameBase = getBlockDefaultClassName(block_name);

registerBlockType(block_name, {
    edit: props => {
        const { attributes, setAttributes, context = {} } = props;
        const {
            aspectRatioMobile,
            aspectRatioTablet,
            aspectRatioLaptop,
            aspectRatioDesktop,
            aspectRatioLargeDesktop,
            aspectRatioXLargeDesktop,
            focalPoint,
            useMediaFocusPoint,
            imageSize,
            innerConstraint,
            linkText,
            postId: selectedPostId,
            postType: selectedPostType = 'inherit',
            style,
        } = attributes;

        // "inherit" means: follow the surrounding query (e.g. Query Loop or
        // Advanced Query Loop) when there is one. Explicit choices win only
        // when the editor has deliberately made them.
        const isInheritType = selectedPostType === 'inherit';
        const contextPostId = context.postId || '';
        const contextPostType = context.postType || '';
        const postType = isInheritType ? contextPostType || 'page' : selectedPostType;
        const inheritedPostId =
            contextPostId && (isInheritType || contextPostType === selectedPostType)
                ? contextPostId
                : '';
        const postId = selectedPostId || inheritedPostId;

        const [defaultRatios, themeRatios] = useSettings(
            'dimensions.aspectRatios.default',
            'dimensions.aspectRatios.theme'
        );

        const aspectRatios = [
            ...(defaultRatios || []),
            ...(themeRatios || []),
            {
                ratio: 'stretch',
                name: _x('Stretch height', 'Aspect ratio option', 'pt-must-use'),
            },
            {
                ratio: '100svh',
                name: _x('100vh', 'Aspect ratio option', 'pt-must-use'),
            },
        ];

        const aspectRatioOptions = aspectRatios.map(ratio => {
            return {
                value: ratio.ratio,
                label: ratio.name,
            };
        });

        const innerStyles = innerStylesCalc(style),
            contentStyles = contentStylesCalc(style),
            outerStyles = outerStylesCalc(attributes);

        const blockProps = useBlockProps({
            style: outerStyles,
            className: innerConstraint ? 'is-style-inner-constraint' : '',
        });

        const pageData = useSelect(select => {
            return select('core').getEntityRecord('postType', postType, postId);
        }, [postType, postId]);

        const presetImageSizes = useSelect(select => {
            return select('core/editor').getEditorSettings().imageSizes;
        });

        const pages = useSelect(select => {
            return select('core').getEntityRecords('postType', postType, {
                per_page: -1,
                order: 'asc',
                orderby: 'title',
            });
        }, [postType]);

        const postTypeOptions = useSelect(select => {
            const types = select('core').getPostTypes({ per_page: -1 });
            return (types || [])
                .filter(type => type.viewable && type.slug !== 'attachment')
                .map(type => ({ value: type.slug, label: type.name }));
        }, []);

        const selectPages = [
            {
                label: inheritedPostId
                    ? _x('Inherit from query', 'Block setting', 'pt-must-use')
                    : _x('Select a post', 'Block setting', 'pt-must-use'),
                value: 0,
            },
        ];

        if (pages?.length) {
            pages.forEach(page => {
                selectPages.push({
                    label: page.title?.rendered || `#${page.id}`,
                    value: page.id,
                });
            });
        }

        return (
            <>
                <InspectorControls>
                    <PanelBody title={_x('Settings', 'Block settings', 'pt-must-use')}>
                        <PanelRow>
                            <SelectControl
                                label={_x('Post type', 'Block setting', 'pt-must-use')}
                                value={selectedPostType}
                                options={[
                                    {
                                        value: 'inherit',
                                        label: _x(
                                            'Inherit from query',
                                            'Block setting',
                                            'pt-must-use'
                                        ),
                                    },
                                    ...(postTypeOptions.length
                                        ? postTypeOptions
                                        : [{ value: 'page', label: 'Pages' }]),
                                ]}
                                onChange={postType => setAttributes({ postType, postId: '' })}
                            />
                        </PanelRow>
                        <PanelRow>
                            {!pages && <Spinner />}
                            {!!pages && (
                                <SelectControl
                                    label={_x('Choose post', 'Block setting', 'pt-must-use')}
                                    value={selectedPostId || 0}
                                    options={selectPages}
                                    onChange={postId =>
                                        setAttributes({ postId: postId === '0' ? '' : postId })
                                    }
                                />
                            )}
                        </PanelRow>
                        <PanelRow>
                            <ToggleControl
                                label={_x(
                                    'Constrain content width',
                                    'Block setting',
                                    'pt-must-use'
                                )}
                                checked={!!innerConstraint}
                                onChange={() =>
                                    setAttributes({ innerConstraint: !innerConstraint })
                                }
                            />
                        </PanelRow>
                        {!!presetImageSizes?.length && (
                            <PanelRow>
                                <SelectControl
                                    label={_x('Image size', 'Block setting', 'pt-must-use')}
                                    value={imageSize}
                                    options={presetImageSizes.map(size => ({
                                        label: size.name,
                                        value: size.slug,
                                    }))}
                                    onChange={imageSize => setAttributes({ imageSize })}
                                />
                            </PanelRow>
                        )}
                        <PanelRow>
                            <SelectControl
                                label={_x(
                                    'Aspect ratio (1920)',
                                    'SelectControl label',
                                    'pt-must-use'
                                )}
                                value={aspectRatioXLargeDesktop}
                                options={aspectRatioOptions}
                                onChange={aspectRatioXLargeDesktop =>
                                    setAttributes({ aspectRatioXLargeDesktop })
                                }
                            />
                        </PanelRow>
                        <PanelRow>
                            <SelectControl
                                label={_x(
                                    'Aspect ratio (1600)',
                                    'SelectControl label',
                                    'pt-must-use'
                                )}
                                value={aspectRatioLargeDesktop}
                                options={aspectRatioOptions}
                                onChange={aspectRatioLargeDesktop =>
                                    setAttributes({ aspectRatioLargeDesktop })
                                }
                            />
                        </PanelRow>
                        <PanelRow>
                            <SelectControl
                                label={_x(
                                    'Aspect ratio (1440)',
                                    'SelectControl label',
                                    'pt-must-use'
                                )}
                                value={aspectRatioDesktop}
                                options={aspectRatioOptions}
                                onChange={aspectRatioDesktop =>
                                    setAttributes({ aspectRatioDesktop })
                                }
                            />
                        </PanelRow>
                        <PanelRow>
                            <SelectControl
                                label={_x(
                                    'Aspect ratio (1280)',
                                    'SelectControl label',
                                    'pt-must-use'
                                )}
                                value={aspectRatioLaptop}
                                options={aspectRatioOptions}
                                onChange={aspectRatioLaptop => setAttributes({ aspectRatioLaptop })}
                            />
                        </PanelRow>
                        <PanelRow>
                            <SelectControl
                                label={_x(
                                    'Aspect ratio (768)',
                                    'SelectControl label',
                                    'pt-must-use'
                                )}
                                value={aspectRatioTablet}
                                options={aspectRatioOptions}
                                onChange={aspectRatioTablet => setAttributes({ aspectRatioTablet })}
                            />
                        </PanelRow>
                        <PanelRow>
                            <SelectControl
                                label={_x(
                                    'Aspect ratio (Mobile)',
                                    'SelectControl label',
                                    'pt-must-use'
                                )}
                                value={aspectRatioMobile}
                                options={aspectRatioOptions}
                                onChange={aspectRatioMobile => setAttributes({ aspectRatioMobile })}
                            />
                        </PanelRow>
                        {postId &&
                            pageData &&
                            pageData?.featured_image?.media_details?.sizes?.[imageSize]
                                ?.source_url && (
                                <>
                                    <PanelRow>
                                        <ToggleControl
                                            label={_x(
                                                'Use media library default',
                                                'Block setting',
                                                'pt-must-use'
                                            )}
                                            help={_x(
                                                'Use the focus point set on each image in the media library. The focal point below is used for images which have none.',
                                                'Block setting help',
                                                'pt-must-use'
                                            )}
                                            checked={!!useMediaFocusPoint}
                                            onChange={() =>
                                                setAttributes({
                                                    useMediaFocusPoint: !useMediaFocusPoint,
                                                })
                                            }
                                        />
                                    </PanelRow>
                                    <PanelRow>
                                        <FocalPointPicker
                                            label={_x(
                                                'Image focal point',
                                                'Block setting',
                                                'pt-must-use'
                                            )}
                                            url={
                                                pageData.featured_image.media_details.sizes?.[
                                                    imageSize
                                                ].source_url
                                            }
                                            value={focalPoint}
                                            onChange={focalPoint => setAttributes({ focalPoint })}
                                        />
                                    </PanelRow>
                                </>
                            )}
                    </PanelBody>
                </InspectorControls>
                <div {...blockProps}>
                    {!postId && (
                        <div className='c-editormessage'>
                            {_x(
                                'No post selected. Choose one, or place this block in a query loop.',
                                'Block placeholder',
                                'pt-must-use'
                            )}
                        </div>
                    )}
                    {!!postId && !pageData && (
                        <div className='c-editormessage'>
                            <div className='c-editormessage__row'>
                                <Spinner />
                                <span>
                                    {_x('Loading page data...', 'Block placeholder', 'pt-must-use')}
                                </span>
                            </div>
                        </div>
                    )}
                    {pageData && (
                        <div className={`${classNameBase}__inner`} style={innerStyles}>
                            <div className={`${classNameBase}__content`} style={contentStyles}>
                                <h2 className={`${classNameBase}__title`}>
                                    {pageData.title?.rendered}
                                </h2>
                                {pageData.excerpt?.rendered ? (
                                    <div
                                        className={`${classNameBase}__excerpt`}
                                        dangerouslySetInnerHTML={{
                                            __html: pageData.excerpt.rendered,
                                        }}
                                    />
                                ) : (
                                    !!pageData.teaser_excerpt && (
                                        <div className={`${classNameBase}__excerpt`}>
                                            {pageData.teaser_excerpt}
                                        </div>
                                    )
                                )}
                                <div
                                    className={`${classNameBase}__link-wrapper wp-block-button is-style-with-arrow-right has-smaller-font-size`}
                                >
                                    <RichText
                                        placeholder={_x(
                                            'Add link text…',
                                            'Block placeholder',
                                            'pt-must-use'
                                        )}
                                        tagName='div'
                                        className={`${classNameBase}__link wp-block-button__link has-transparent-background-color has-background wp-element-button`}
                                        value={linkText}
                                        onChange={linkText => setAttributes({ linkText })}
                                    />
                                </div>
                            </div>
                            <Image
                                props={{
                                    classNameBase,
                                    postId,
                                    pageData,
                                    imageSize,
                                    focalPoint,
                                    useMediaFocusPoint,
                                }}
                            />
                        </div>
                    )}
                </div>
            </>
        );
    },
});
