<?php

namespace NyroDev\UtilityBundle\DependencyInjection;

use NyroDev\UtilityBundle\Services\AntiSpamService;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $builder = new TreeBuilder('nyro_dev_utility');
        $rootNode = $builder->getRootNode($builder, 'nyro_dev_utility');

        $supportedDrivers = ['orm', 'mongodb'];

        $rootNode
            ->children()
                ->scalarNode('db_driver')
                    ->validate()
                        ->ifNotInArray($supportedDrivers)
                        ->thenInvalid('The driver %s is not supported. Please choose one of '.json_encode($supportedDrivers))
                    ->end()
                    ->cannotBeOverwritten()
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('model_manager_name')->defaultNull()->end()
                ->booleanNode('show_edit_id')->defaultTrue()->end()
                ->booleanNode('dateFormatUseOffsetDefault')->defaultFalse()->end()
                ->booleanNode('setLocale')->defaultFalse()->end()
                ->booleanNode('setContentLanguageResponse')->defaultFalse()->end()
                ->scalarNode('translationDb')->defaultValue('')->end()
                ->arrayNode('browser')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('defaultEnable')->defaultFalse()->end()
                        ->scalarNode('defaultRoute')->defaultValue('')->end()
                        ->booleanNode('allowAddDir')->defaultFalse()->end()
                    ->end()
                ->end()
                ->scalarNode('pluploadMaxFileSize')->defaultValue('')->end()
                ->arrayNode('share')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('title')->defaultValue('')->end()
                        ->scalarNode('description')->defaultValue('')->end()
                        ->scalarNode('keywords')->defaultValue('')->end()
                        ->scalarNode('image')->defaultValue('')->end()
                    ->end()
                ->end()
                ->arrayNode('image')
                    ->prototype('array')
                        ->children()
                            ->integerNode('w')->defaultValue(0)->end()
                            ->integerNode('h')->defaultValue(0)->end()
                            ->integerNode('maxw')->defaultValue(0)->end()
                            ->integerNode('maxh')->defaultValue(0)->end()
                            ->scalarNode('quality')->defaultValue(80)->end()
                            ->booleanNode('fit')->defaultTrue()->end()
                            ->scalarNode('center')->defaultValue('CC')->end() // First value is horizontal (L, C, R), second is vertical (T, C, B)
                            ->booleanNode('tile')->defaultFalse()->end() // Used with center to create 9 tiles from original image
                            ->booleanNode('useMaxResize')->defaultFalse()->end()
                            ->booleanNode('useGivenDimensions')->defaultFalse()->end()
                            ->booleanNode('dontResizeSmaller')->defaultFalse()->end()
                            ->scalarNode('bgColor')->defaultValue('ffffff')->end()
                            ->booleanNode('ignoreAnimatedGif')->defaultFalse()->end()
                            ->arrayNode('filters')
                                ->defaultValue([])
                                ->prototype('variable')->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('redirectIfNotUrl_params')
                    ->defaultValue(['utm_medium', 'utm_source', 'utm_campaign', 'utm_content', 'utm_term'])
                    ->prototype('scalar')->end()
                ->end()
                ->append($this->getAntiSpamNode())
            ->end();

        return $builder;
    }

    private function getAntiSpamNode(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('antispam'))->getRootNode();

        $isNotArray = static fn ($value) => !is_array($value);

        $node
            ->addDefaultsIfNotSet()
            ->info('Antispam protection, see AntiSpamService::PROFILE_DEFAULTS for profile default values.')
            ->children()
                ->scalarNode('field_name')->defaultValue('_fts')->cannotBeEmpty()->info('Name of the hidden token field')->end()
                ->scalarNode('honeypot_field')->defaultValue('dummytcha')->cannotBeEmpty()->info('Name of the honeypot field added to Symfony forms')->end()
                ->scalarNode('secret')->defaultValue('%kernel.secret%')->cannotBeEmpty()->info('Secret used to sign tokens')->end()
                ->scalarNode('cache_pool')->defaultValue('cache.app')->cannotBeEmpty()->info('Cache pool service used for rate limit')->end()
                ->scalarNode('log_channel')->defaultValue('antispam')->info('Monolog channel used to log rejections')->end()
                ->arrayNode('profiles')
                    ->info('Profiles configuration. Every profile inherits from bundle defaults then "default" profile.')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->integerNode('min_delay')->min(0)->info('Minimum delay in seconds between page display and submit')->end()
                            ->integerNode('max_age')->min(0)->info('Maximum token age in seconds (0 to disable)')->end()
                            ->integerNode('rate_limit')->min(0)->info('Maximum number of submits per IP during rate_window (0 to disable)')->end()
                            ->integerNode('rate_window')->min(1)->info('Rate limit window in seconds')->end()
                            ->arrayNode('reject')
                                ->children()
                                    ->enumNode('mode')
                                        ->values([AntiSpamService::MODE_EXCEPTION, AntiSpamService::MODE_FORM_ERROR])
                                        ->info('For Symfony forms: throw an AntiSpamException, or add an error to the form')
                                    ->end()
                                    ->integerNode('status_code')->min(400)->max(599)->info('HTTP status code of the AntiSpamException')->end()
                                    ->scalarNode('message')->info('Message (or translation key) of the exception or form error')->end()
                                ->end()
                            ->end()
                            ->arrayNode('gibberish')
                                ->children()
                                    ->booleanNode('enabled')->end()
                                    ->integerNode('threshold')->min(1)->info('Number of suspicious fields needed to reject')->end()
                                    ->variableNode('no_digit')
                                        ->info('List of fields that should never contain a digit')
                                        ->validate()->ifTrue($isNotArray)->thenInvalid('no_digit must be a list of field names')->end()
                                    ->end()
                                    ->variableNode('random_token')
                                        ->info('List of fields that should not look like a random token')
                                        ->validate()->ifTrue($isNotArray)->thenInvalid('random_token must be a list of field names')->end()
                                    ->end()
                                    ->variableNode('must_contain_space')
                                        ->info('Fields that should contain a space, as field name => minimum length to check')
                                        ->validate()->ifTrue($isNotArray)->thenInvalid('must_contain_space must be a map of field name => min length')->end()
                                    ->end()
                                    ->variableNode('regex')
                                        ->info('Fields that should match a regex when not empty, as field name => regex')
                                        ->validate()->ifTrue($isNotArray)->thenInvalid('regex must be a map of field name => regex')->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $node;
    }
}
