<?php namespace ewma\dev\phpstorm\controllers;

class Nav extends \Controller
{
    private $sourceFilePath;

    private $sourceFileHostPath;

    private $sourceFileContent;

    private $line;

    private $column;

    private $lineContent;

    public function handle()
    {
        $filePath = $this->data('file_path');

        $fileAbsPath = abs_path($filePath);

        if (file_exists($fileAbsPath)) {
            $this->sourceFilePath = $fileAbsPath;
            $this->sourceFileHostPath = force_l_slash(path($this->app->getConfig('app/root'), $filePath));

            $this->line = $this->data('line');
            $this->column = $this->data('column');

            $this->sourceFileContent = file($fileAbsPath);

            $this->lineContent = $this->sourceFileContent[$this->line - 1] ?? null;

            if (null !== $this->lineContent) {
                $this->logInfo();

                return $this->perform();
            }
        }
    }

    private function logInfo()
    {
        $this->log('file_path: ' . $this->sourceFilePath);
        $this->log('line: ' . $this->line);
        $this->log('column: ' . $this->column);
    }

    private function perform()
    {
        if ($this->data('action') == 'open_file') {
            return $this->performOpenFile();
        }

        if ($this->data('action') == 'open_call_center') {
            return $this->performOpenCallCenter();
        }

        if ($this->data('action') == 'open_node') {
            $this->performOpenNode();
        }
    }

    private function performOpenFile()
    {
        $possiblePath = $this->getQuotedStringUnderCursor();

        if ($possiblePath) {
            $sourceType = $this->detectSource();

            if ('controller' == $sourceType) {
                $sourceNode = $this->sourceControllerNode;

                $path = $sourceNode->_p($possiblePath);

                $this->log($possiblePath . '@' . $sourceNode->_p());
                $this->log('-> ' . $path);

                if (false !== strpos($path, '|')) {
                    [$path, $instance] = explode('|', $path);
                }

                [$path, $method, $args] = array_pad(explode(':', $path), 3, null);

                $this->log($path);
                $this->log($method);

                $targetNode = $this->n($path);

                $controllerFilePath = $targetNode->_nodeFilePath(false, 'controllers') . '.php';

                if (file_exists($controllerFilePath)) {
                    [$targetLine, $targetColumn] = $this->getControllerTargetPos($controllerFilePath, $method);

                    $targetLine += 1;
                    $targetColumn += 1;

                    $command = '/usr/bin/env phpstorm --line "' . $targetLine . '" "' . force_l_slash(path($this->app->getConfig('app/root'), $controllerFilePath)) . '"';

                    if ($this->app->getConfig('docker/use')) {
                        return $command;
                    } else {
                        exec($command);
                    }

                    $this->log($targetLine . ':' . $targetColumn);
                } else {
                    $this->log('NOT EXISTS ' . $controllerFilePath);
                }
            }
        }
    }

    private function performOpenCallCenter()
    {
        $sourceType = $this->detectSource();

        if ('controller' == $sourceType) {
            $content = $this->sourceFileContent;

            $contentBefore = array_slice($content, 0, $this->line);
            $contentBefore = array_reverse($contentBefore);

            $method = false;
            foreach ($contentBefore as $lineContent) {
                if (preg_match('/function\s+(\S+)\s?\(/', $lineContent, $match)) {
                    $method = $match[1];

                    break;
                }
            }

            if ($method) {
                $callPath = '\\' . $this->sourceControllerNode->__meta__->moduleNamespace . ' ' . $this->sourceControllerNode->__meta__->nodePath . ':' . $method;
                $callPath = str_replace(' main', '~', $callPath);

                $callsIds = table_ids(\ewma\callCenter\models\Call::where('path', $callPath)->get());

                if (count($callsIds)) {
                    $data = [
                        'action'    => 'open_calls',
                        'calls_ids' => $callsIds
                    ];
                } else {
                    $data = [
                        'action'    => 'create_call',
                        'call_path' => $callPath
                    ];
                }

                $url = abs_url('cp/call-center/' . xj64h_($data));

                $command = '/usr/bin/env google-chrome ' . $url;

                if ($this->app->getConfig('docker/use')) {
                    return $command;
                } else {
                    exec($command);
                }
            }
        }
    }

    private function performOpenNode()
    {
        $sourceFilePath = $this->sourceFileHostPath;

        $regexp = '^' . str_replace('/', '\\/', $this->app->getConfig('app/root')) . '\/modules\/(?<modulePath>.*)\/-\/(controllers|css|less|js|templates)\/(?<nodePath>.*)\.(?<ext>.*)';

        if (preg_match('/' . $regexp . '/', $sourceFilePath, $match)) {
            $nodeType = [
                            'php'  => 'controller',
                            'js'   => 'js',
                            'css'  => 'css',
                            'less' => 'less',
                            'tpl'  => 'template'
                        ][$match['ext']] ?? false;

            if ($nodeType) {
                $target = [
                    'type'        => 'node',
                    'module_path' => $match['modulePath'],
                    'node_path'   => $match['nodePath'],
                    'node_type'   => $nodeType
                ];

                pusher('ewma_dev')->trigger('open_target', [
                    'target' => xj64_($target)
                ]);
            }
        }
    }

    private function getControllerTargetPos($controllerFilePath, $method)
    {
        $lines = file($controllerFilePath);

        $matchedAtLine = 0;

        foreach ($lines as $line => $lineContent) {
            if (preg_match('/function\s+' . $method . '\s?\(/', $lineContent, $match)) {
                $matchedAtLine = $line;

                break;
            }
        }

        return [$matchedAtLine, 3];
    }

    private function getQuotedStringUnderCursor()
    {
        $left = substr($this->lineContent, 0, $this->column);
        $right = substr($this->lineContent, $this->column);

        $leftQuotePos = strrpos($left, '\'');
        $rightQuotePos = strpos($right, '\'') + $this->column;

        if (false !== $leftQuotePos && false !== $rightQuotePos) {
            $path = substr($this->lineContent, $leftQuotePos + 1, $rightQuotePos - $leftQuotePos - 1);

            return $path;
        }
    }

    /**
     * @var \Controller
     */
    private $sourceControllerNode;

    private function detectSource()
    {
        $content = (string)read($this->sourceFilePath);

        $namespaceMatched = preg_match('/namespace\s(.*);/', $content, $namespaceMatch);
        $classMatched = preg_match('/class\s(.*)\sextends (.*)/', $content, $classMatch);

        if ($namespaceMatched && $classMatched) {
            $namespace = $namespaceMatch[1];
            $className = $classMatch[1];

            $class = force_l_backslash($namespace . '\\' . $className);
            $parentClass = $classMatch[2];

            $classPathArray = explode('\\', $class);

            if (in_array('controllers', $classPathArray)) {
                array_shift($classPathArray);

                $classPathArray[count($classPathArray) - 1] = lcfirst(end($classPathArray));

                $pos = array_search('controllers', $classPathArray);

                $moduleNamespace = implode('\\', array_slice($classPathArray, 0, $pos));
                $nodePath = implode('/', array_slice($classPathArray, $pos + 1));

                $module = app()->modules->getByNamespace($moduleNamespace);

                $this->sourceControllerNode = $module->getController()->n($nodePath);

                return 'controller';
            }
        }
    }

    //
    //
    //

    private function parseLine($line)
    {
        if (preg_match_all('/->([ncvsd]|css|js|_p|_abs)\([\'"](.*)[\'"]/U', $line, $matches)) {
            $match = $matches[0];

            return [$match[1], $match[2]];
        }
    }
}
