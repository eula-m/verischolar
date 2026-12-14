/* VeriScholar address suggestions and strict hierarchy validation.
 * Students may type in all location fields, but Province, City/Municipality,
 * and Barangay must exactly match PSGC entries and belong to one another.
 * Street / House No. remains free text.
 */
(function () {
    'use strict';

    var API = 'https://psgc.gitlab.io/api';
    var NCR_REGION = '130000000';
    var cache = {};

    function getJSON(path) {
        if (!cache[path]) {
            cache[path] = fetch(API + path).then(function (response) {
                if (!response.ok) { throw new Error('PSGC request failed: ' + response.status); }
                return response.json();
            }).catch(function (error) { delete cache[path]; throw error; });
        }
        return cache[path];
    }
    function norm(value) {
        return String(value || '').toLocaleLowerCase().replace(/\s+/g, ' ').trim();
    }
    function filter(list, text, limit) {
        var term = norm(text), starts = [], words = [], inside = [];
        list.forEach(function (item) {
            var name = norm(item.name), at = name.indexOf(term);
            if (at === 0) { starts.push(item); }
            else if (at > 0 && name.charAt(at - 1) === ' ') { words.push(item); }
            else if (at > 0) { inside.push(item); }
        });
        return starts.concat(words, inside).slice(0, limit || 12);
    }
    function exact(list, value) {
        var target = norm(value);
        return list.find(function (item) { return norm(item.name) === target; }) || null;
    }
    function items(list) { return list.map(function (item) { return { label: item.name, value: item.name }; }); }
    function provinces() {
        return getJSON('/provinces.json').then(function (rows) {
            var list = rows.map(function (row) { return { name: row.name, code: row.code }; });
            list.push({ name: 'Metro Manila', code: 'NCR' });
            return list.sort(function (a, b) { return a.name.localeCompare(b.name); });
        });
    }
    function cities(province) {
        var path = province.code === 'NCR'
            ? '/regions/' + NCR_REGION + '/cities-municipalities.json'
            : '/provinces/' + province.code + '/cities-municipalities.json';
        return getJSON(path).then(function (rows) {
            return rows.map(function (row) { return { name: row.name, code: row.code }; });
        });
    }
    function barangays(city) {
        return getJSON('/cities-municipalities/' + city.code + '/barangays.json').then(function (rows) {
            return rows.map(function (row) { return { name: row.name, code: row.code }; });
        });
    }
    function resolveProvince(value) {
        return provinces().then(function (list) { return exact(list, value); });
    }
    function resolveCity(province, value) {
        if (!province) { return Promise.resolve(null); }
        return cities(province).then(function (list) { return exact(list, value); });
    }
    function resolveBarangay(city, value) {
        if (!city) { return Promise.resolve(null); }
        return barangays(city).then(function (list) { return exact(list, value); });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var provinceInput = document.getElementById('province');
        var cityInput = document.getElementById('city');
        var barangayInput = document.getElementById('barangay');
        var form = provinceInput && provinceInput.form;
        if (!provinceInput || !cityInput || !barangayInput || !window.VSSuggest) { return; }

        // All three fields remain typeable. The suggestions narrow as the student types.
        provinceInput.disabled = false;
        cityInput.disabled = false;
        barangayInput.disabled = false;

        var fields = {
            province: { input: provinceInput, message: 'Enter a valid Philippine province from the suggested locations.' },
            city: { input: cityInput, message: 'Enter a city or municipality that belongs to the selected province.' },
            barangay: { input: barangayInput, message: 'Enter a barangay that belongs to the selected city or municipality.' }
        };
        var busy = false;

        function feedback(input) {
            var node = document.getElementById(input.id + '-feedback');
            if (!node) {
                node = document.createElement('div');
                node.id = input.id + '-feedback';
                node.className = 'invalid-feedback address-feedback';
                input.insertAdjacentElement('afterend', node);
            }
            return node;
        }
        function invalid(key, message) {
            var input = fields[key].input;
            input.classList.add('is-invalid');
            input.classList.remove('is-valid');
            input.setAttribute('aria-invalid', 'true');
            input.setCustomValidity(message || fields[key].message);
            feedback(input).textContent = message || fields[key].message;
        }
        function valid(input) {
            input.classList.remove('is-invalid');
            input.classList.add('is-valid');
            input.setAttribute('aria-invalid', 'false');
            input.setCustomValidity('');
            feedback(input).textContent = '';
        }
        function clearDownstream(key) {
            if (key === 'province') {
                cityInput.value = '';
                barangayInput.value = '';
                cityInput.setCustomValidity('');
                barangayInput.setCustomValidity('');
                cityInput.classList.remove('is-valid', 'is-invalid');
                barangayInput.classList.remove('is-valid', 'is-invalid');
                feedback(cityInput).textContent = '';
                feedback(barangayInput).textContent = '';
            } else if (key === 'city') {
                barangayInput.value = '';
                barangayInput.setCustomValidity('');
                barangayInput.classList.remove('is-valid', 'is-invalid');
                feedback(barangayInput).textContent = '';
            }
        }
        ['province', 'city', 'barangay'].forEach(function (key) {
            fields[key].input.addEventListener('input', function () {
                this.setCustomValidity('');
                this.classList.remove('is-valid');
                if (key === 'province' || key === 'city') { clearDownstream(key); }
            });
            fields[key].input.addEventListener('blur', function () {
                if (this.value.trim()) { validateField(key); }
            });
        });

        VSSuggest.attach(provinceInput, {
            minChars: 1,
            source: function (text) {
                return provinces().then(function (list) { return items(filter(list, text, 15)); })
                    .catch(function () { invalid('province', 'The official location list is unavailable. Please try again.'); return []; });
            }
        });
        VSSuggest.attach(cityInput, {
            minChars: 1,
            source: function (text) {
                return resolveProvince(provinceInput.value).then(function (p) {
                    return p ? cities(p).then(function (list) { return items(filter(list, text, 15)); }) : [];
                }).catch(function () { return []; });
            }
        });
        VSSuggest.attach(barangayInput, {
            minChars: 1,
            source: function (text) {
                return resolveProvince(provinceInput.value).then(function (p) {
                    return resolveCity(p, cityInput.value);
                }).then(function (c) {
                    return c ? barangays(c).then(function (list) { return items(filter(list, text, 20)); }) : [];
                }).catch(function () { return []; });
            }
        });

        function validateField(key) {
            if (key === 'province') {
                return resolveProvince(provinceInput.value).then(function (p) {
                    if (p) { valid(provinceInput); return true; }
                    invalid('province'); return false;
                }).catch(function () {
                    invalid('province', 'Unable to verify the official location list. Please try again.');
                    return false;
                });
            }
            if (key === 'city') {
                return resolveProvince(provinceInput.value).then(function (p) {
                    if (!p) { invalid('province'); return false; }
                    return resolveCity(p, cityInput.value).then(function (c) {
                        if (c) { valid(provinceInput); valid(cityInput); return true; }
                        invalid('city'); return false;
                    });
                }).catch(function () {
                    invalid('city', 'Unable to verify the official city/municipality list. Please try again.');
                    return false;
                });
            }
            return resolveProvince(provinceInput.value).then(function (p) {
                if (!p) { invalid('province'); return false; }
                return resolveCity(p, cityInput.value);
            }).then(function (c) {
                if (!c) { invalid('city'); return false; }
                return resolveBarangay(c, barangayInput.value);
            }).then(function (b) {
                if (b) { valid(provinceInput); valid(cityInput); valid(barangayInput); return true; }
                invalid('barangay'); return false;
            }).catch(function () {
                invalid('barangay', 'Unable to verify the official barangay list. Please try again.');
                return false;
            });
        }

        function validateAll(showAll) {
            if (busy) { return Promise.resolve(false); }
            busy = true;
            var p = null, c = null, b = null;
            return resolveProvince(provinceInput.value).then(function (province) {
                p = province;
                if (!p) { throw { field: 'province' }; }
                return resolveCity(p, cityInput.value);
            }).then(function (city) {
                c = city;
                if (!c) { throw { field: 'city' }; }
                return resolveBarangay(c, barangayInput.value);
            }).then(function (barangay) {
                b = barangay;
                if (!b) { throw { field: 'barangay' }; }
                valid(provinceInput);
                valid(cityInput);
                valid(barangayInput);
                return true;
            }).catch(function (error) {
                if (error && error.field) {
                    if (showAll) {
                        invalid(error.field);
                        var first = fields[error.field].input;
                        first.focus();
                    } else {
                        invalid(error.field);
                    }
                } else {
                    invalid('province', 'Unable to verify the official Philippine location list. Check your internet connection and try again.');
                }
                return false;
            }).then(function (result) { busy = false; return result; });
        }

        if (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.addressVerified === '1') {
                    form.dataset.addressVerified = '0';
                    return;
                }
                event.preventDefault();
                event.stopImmediatePropagation();
                validateAll(true).then(function (ok) {
                    if (!ok) { return; }
                    if (!form.checkValidity()) { form.reportValidity(); return; }
                    form.dataset.addressVerified = '1';
                    if (form.requestSubmit) { form.requestSubmit(event.submitter || undefined); }
                    else { form.submit(); }
                });
            }, true);
        }
    });
})();
