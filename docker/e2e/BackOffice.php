<?php

declare(strict_types=1);

/**
 * Minimal browser for the PrestaShop back office (8.1 legacy login and 9.x Symfony login).
 */
final class BackOffice
{
    private const BASE = 'http://localhost';
    private string $cookies;
    private string $host;
    /** Address of the last page, after redirections. */
    private string $location = '';

    public function __construct(string $domain)
    {
        $this->host = $domain;
        $this->cookies = (string) tempnam(sys_get_temp_dir(), 'bo');
    }

    /**
     * @return string HTML of the module's configuration page
     */
    public function login(string $email, string $password): string
    {
        $page = $this->request('/admin-dev/');
        $form = $this->form($page, 'passwd');
        if (isset($form['fields']['_token'])) {
            $page = $this->request($form['action'], ['email' => $email, 'passwd' => $password] + $form['fields']);
        } else {
            $answer = json_decode($this->request('/admin-dev/index.php?controller=AdminLogin', [
                'ajax' => 1, 'controller' => 'AdminLogin', 'submitLogin' => 1, 'email' => $email, 'passwd' => $password,
                'redirect' => 'AdminDashboard',
            ]), true);
            if (!is_array($answer) || $answer['hasErrors']) {
                throw new RuntimeException('Back office login refused: ' . json_encode($answer));
            }
            $page = $this->request($answer['redirect']);
        }
        if (1 !== preg_match('/href="([^"]*odooconnector\/configuration[^"]*)"/', $page, $match)) {
            throw new RuntimeException('The module has no menu entry (is the login correct?).');
        }

        return $this->request(html_entity_decode($match[1]));
    }

    public function follow(string $html, string $path): string
    {
        if (1 !== preg_match('/href="([^"]*' . preg_quote($path, '/') . '[^"]*)"/', $html, $match)) {
            throw new RuntimeException("No link to $path.");
        }

        return $this->request(html_entity_decode($match[1]));
    }

    /**
     * Submits the form containing $field, as a browser would.
     *
     * @param array<string, mixed> $values
     */
    public function submit(string $html, string $field, array $values = []): string
    {
        $form = $this->form($html, $field);

        return $this->request($form['action'] ?: $this->location, $values + $form['fields']);
    }

    /**
     * Submits the button form whose action contains $path.
     *
     * @param array<string, mixed> $override
     */
    public function press(string $html, string $path, array $override = []): string
    {
        foreach ($this->forms($html) as $form) {
            if (str_contains($form['action'], $path)) {
                return $this->request($form['action'], $override + $form['fields']);
            }
        }
        throw new RuntimeException("No button for $path.");
    }

    /**
     * @return array{action: string, fields: array<string, mixed>}
     */
    private function form(string $html, string $field): array
    {
        foreach ($this->forms($html) as $form) {
            if (array_key_exists($field, $form['fields'])) {
                return $form;
            }
        }
        throw new RuntimeException("No form with the field $field at {$this->location}.");
    }

    /**
     * @return list<array{action: string, fields: array<string, mixed>}>
     */
    private function forms(string $html): array
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $xpath = new DOMXPath($document);
        $forms = [];
        foreach ($xpath->query('//form') as $node) {
            $fields = [];
            foreach ($xpath->query('.//input[@name]|.//select[@name]|.//textarea[@name]', $node) as $input) {
                $name = $input->getAttribute('name');
                if ('select' === $input->nodeName) {
                    $selected = $xpath->query('.//option[@selected]', $input);
                    $first = $xpath->query('.//option', $input);
                    $option = $selected->item(0) ?? $first->item(0);
                    $fields[$name] = $option?->getAttribute('value') ?? '';
                } elseif (in_array($input->getAttribute('type'), ['checkbox', 'radio'], true)) {
                    if ($input->hasAttribute('checked')) {
                        str_ends_with($name, '[]') ? $fields[$name][] = $input->getAttribute('value') : $fields[$name] = $input->getAttribute('value');
                    }
                } elseif ('submit' !== $input->getAttribute('type')) {
                    $fields[$name] = $input->getAttribute('value');
                }
            }
            $forms[] = ['action' => html_entity_decode($node->getAttribute('action')), 'fields' => $fields];
        }

        return $forms;
    }

    /**
     * @param array<string, mixed>|null $post
     */
    private function request(string $url, ?array $post = null): string
    {
        $url = (string) preg_replace('#^https?://[^/]+#', '', $url);
        if (!str_starts_with($url, '/')) {
            $url = '/admin-dev/' . $url;
        }
        for ($hop = 0; $hop < 8; ++$hop) {
            $curl = curl_init(self::BASE . $url);
            $next = null;
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_COOKIEJAR => $this->cookies,
                CURLOPT_COOKIEFILE => $this->cookies,
                CURLOPT_TIMEOUT => 180,
                CURLOPT_HTTPHEADER => ['Host: ' . $this->host],
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$next): int {
                    if (0 === stripos($line, 'location:')) {
                        $next = trim(substr($line, 9));
                    }

                    return strlen($line);
                },
            ]);
            if (null !== $post) {
                // "name[]" => [a, b] must not become "name[][0]".
                $body = [];
                foreach ($post as $name => $value) {
                    foreach ((array) $value as $item) {
                        $body[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $item);
                    }
                }
                curl_setopt($curl, CURLOPT_POSTFIELDS, implode('&', $body));
            }
            $html = (string) curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            unset($curl);
            $this->location = $url;
            if (null === $next) {
                if ($status >= 400) {
                    throw new RuntimeException("HTTP $status on $url: " . substr(trim(strip_tags($html)), 0, 600));
                }

                return $html;
            }
            $post = null;
            $url = (string) preg_replace('#^https?://[^/]+#', '', $next);
            if (!str_starts_with($url, '/')) {
                $url = '/admin-dev/' . $url;
            }
        }
        throw new RuntimeException("Too many redirections from $url.");
    }
}
